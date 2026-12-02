<?php

namespace App\Services\Commands;

use App\Exceptions\IdempotencyConflictException;
use App\Models\{Account, Biller, Customer, Sale, User, Warehouse};
use App\Services\Domain\SaleDomainService;
use App\Services\WarehouseAccessService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{Auth, DB, Validator};
use Illuminate\Validation\ValidationException;

final class SaleCommandService
{
    public function __construct(private SaleDomainService $domain) {}

    /** Existing web transport/notifications stay in their adapter; preserve legacy replay identities. */
    public function createWebSale(array $data, User $actor): Sale
    {
        return $this->domain->createSale($data, $actor);
    }

    public function authorize(User $actor, int $warehouseId): void
    {
        abort_unless($actor->is_active && !$actor->is_deleted && $actor->can('sales-add'), 403);
        $access = app(WarehouseAccessService::class);
        abort_unless($access->isGlobal($actor) || $access->hasValidWarehouseAssignment($actor), 403);
        $access->authorizeWarehouse($warehouseId, $actor);
    }

    /** Source is trusted adapter configuration (api principal or persisted Woo connection), never DTO input. */
    public function identity(string $channel, string $source, string $key): string
    {
        Validator::make(compact('channel','source','key'), [
            'channel'=>'required|in:api,woocommerce', 'source'=>'required|string|max:191', 'key'=>'required|string|max:191',
        ])->validate();
        return hash('sha256', json_encode(['sale.create.v1', $channel, $source, $key], JSON_THROW_ON_ERROR));
    }

    public function execute(array $input, User $actor, string $channel, string $source, string $key): array
    {
        $data = CreateSaleCommand::normalize($input);
        $this->authorize($actor, $data['warehouse_id']);
        $identity = $this->identity($channel, $source, $key);
        $fingerprint = hash('sha256', json_encode([$actor->id, $data], JSON_THROW_ON_ERROR));
        $existing = DB::table('sale_command_receipts')->where('identity', $identity)->first();
        if ($existing) return $this->replay($existing, $actor, $fingerprint);

        // This first contract is single-business. Fiscal submission and online gateway settlement are not implied.
        if (config('database.connections.saleprosaas_landlord')) throw ValidationException::withMessages(['command'=>'Tenant API commands are not supported by version 1.']);
        if (app(\App\Services\ZatcaIntegrationService::class)->isPhase2Configured()) throw ValidationException::withMessages(['command'=>'Fiscal phase 2 commands are not supported by version 1.']);
        foreach ([Customer::class=>'customer_id', Biller::class=>'biller_id', Warehouse::class=>'warehouse_id', \App\Models\Currency::class=>'currency_id'] as $model=>$field) {
            if (!$model::whereKey($data[$field])->where('is_active', true)->exists()) throw ValidationException::withMessages([$field=>'An active record is required.']);
        }
        foreach ($data['payments'] as $payment) {
            if (!Account::whereKey($payment['account_id'])->where('is_active', true)->where('is_payment', true)->exists()) throw ValidationException::withMessages(['payments'=>'An active payment account is required.']);
            if (!app(WarehouseAccessService::class)->isGlobal($actor) && (int) $actor->account_id !== $payment['account_id']) abort(403);
        }
        $previous = Auth::user();
        $previousStockPolicy = config('without_stock');
        config(['without_stock'=>\App\Models\GeneralSetting::latest()->value('without_stock') ?? 'no']);
        Auth::setUser($actor);
        try {
            try {
                return DB::transaction(function () use ($data,$actor,$identity,$fingerprint) {
                    // Unique identity serializes competing commands before any commercial side effect.
                    DB::table('sale_command_receipts')->insert(['identity'=>$identity,'fingerprint'=>$fingerprint,'actor_id'=>$actor->id,'warehouse_id'=>$data['warehouse_id'],'created_at'=>now(),'updated_at'=>now()]);
                    $payload = CreateSaleCommand::legacy($data);
                    $payload['idempotency_key'] = hash('sha256','command-v1:'.$identity);
                    $sale = $this->domain->createSale($payload, $actor, true);
                    $sale->refresh();
                    $paymentIds = $sale->payments()->orderBy('id')->pluck('id')->all();
                    $result = ['version'=>1,'command_id'=>$identity,'sale_id'=>$sale->id,'reference'=>$sale->reference_no,
                        'warehouse_id'=>(int)$sale->warehouse_id,'currency_id'=>(int)$sale->currency_id,
                        'grand_total'=>(string)$sale->grand_total,'paid_amount'=>(string)$sale->paid_amount,
                        'payment_status'=>(int)$sale->payment_status,
                        'payment_ids'=>$paymentIds,
                        'line_ids'=>DB::table('product_sales')->where('sale_id',$sale->id)->orderBy('id')->pluck('id')->all(),
                        'journal_ids'=>DB::table('journal_entries')->where(function ($query) use ($sale,$paymentIds) {
                            $query->where(fn($q)=>$q->where('source_type',Sale::class)->where('source_id',$sale->id))
                                ->orWhere(fn($q)=>$q->where('source_type',\App\Models\Payment::class)->whereIn('source_id',$paymentIds));
                        })->orderBy('id')->pluck('id')->all()];
                    DB::table('sale_command_receipts')->where('identity',$identity)->update(['sale_id'=>$sale->id,'result'=>json_encode($result,JSON_THROW_ON_ERROR),'updated_at'=>now()]);
                    return $result + ['outcome'=>'created'];
                });
            } catch (QueryException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1062) throw $e;
                $winner = DB::table('sale_command_receipts')->where('identity',$identity)->first();
                if (!$winner) throw $e;
                return $this->replay($winner,$actor,$fingerprint);
            }
        } finally {
            config(['without_stock'=>$previousStockPolicy]);
            $previous ? Auth::setUser($previous) : Auth::forgetUser();
        }
    }

    private function replay(object $receipt, User $actor, string $fingerprint): array
    {
        if ((int)$receipt->actor_id !== (int)$actor->id || !hash_equals($receipt->fingerprint,$fingerprint)) throw new IdempotencyConflictException('Command identity already has different intent.');
        $this->authorize($actor,(int)$receipt->warehouse_id);
        return json_decode($receipt->result,true,512,JSON_THROW_ON_ERROR) + ['outcome'=>'replayed'];
    }

    public function lookup(string $identity, User $actor): array
    {
        $receipt = DB::table('sale_command_receipts')->where('identity',$identity)->where('actor_id',$actor->id)->first();
        abort_unless($receipt,404);
        $this->authorize($actor,(int)$receipt->warehouse_id);
        return json_decode($receipt->result,true,512,JSON_THROW_ON_ERROR) + ['outcome'=>'committed'];
    }
}

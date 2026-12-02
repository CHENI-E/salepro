<?php
namespace Modules\Woocommerce\Tests\Support;

use App\Models\{Account,AccountingAccount,AccountingConfig,AccountingPeriod,AccountMapping};
use Illuminate\Support\Facades\DB;

trait WooPaidFixture
{
    protected array $externalPolicy;
    protected array $financialBefore=[];

    protected function enableExternalCollections(): void
    {
        foreach (['accounts','accounting_accounts','account_mappings','accounting_periods','accounting_configs','general_settings'] as $table) $this->financialBefore[$table]=DB::table($table)->get()->map(fn($r)=>(array)$r)->all();
        $account=Account::create(['account_no'=>uniqid('woo-clear'),'name'=>'Synthetic Woo clearing','initial_balance'=>0,'total_balance'=>0,'is_active'=>true,'is_payment'=>true]);
        $clearing=AccountingAccount::create(['code'=>uniqid('WC'),'name'=>'Synthetic Woo clearing','account_type'=>'asset','is_active'=>true,'is_cash_account'=>false,'is_control_account'=>false]);
        AccountMapping::create(['mapped_type'=>Account::class,'mapped_id'=>$account->id,'accounting_account_id'=>$clearing->id]);
        foreach ([['cash','1000','asset'],['accounts_receivable','1100','asset'],['sales_revenue','4100','revenue'],['inventory','1200','asset'],['cost_of_goods_sold','5100','cogs'],['output_tax_payable','2200','liability']] as [$role,$code,$type]) {
            $ledger=AccountingAccount::firstOrCreate(['code'=>$code],['name'=>$role,'account_type'=>$type,'is_active'=>true]);
            AccountMapping::updateOrCreate(['mapped_type'=>$role,'mapped_id'=>0],['accounting_account_id'=>$ledger->id]);
        }
        AccountingPeriod::firstOrCreate(['name'=>'Woo paid fixture period'],['start_date'=>'2000-01-01','end_date'=>'2099-12-31','is_closed'=>false]);
        AccountingConfig::updateOrCreate(['id'=>1],['enabled'=>true,'status'=>'active','start_date'=>'2000-01-01']);
        DB::table('general_settings')->update(['is_payment_approval_required'=>false]);
        $this->externalPolicy=['enabled'=>true,'actor_id'=>auth()->id(),'warehouse_id'=>$this->setting->warehouse_id,'account_id'=>$account->id,'accounting_account_id'=>$clearing->id,
            'currency_id'=>app(\App\Services\Accounting\CurrencyNormalizationService::class)->getBaseCurrencyId(),'providers'=>['stripe','sandbox_reported']];
        config(['external_collections.sources'=>['connection:'.$this->setting->id=>$this->externalPolicy]]);
    }

    protected function cleanupExternalConfiguration(): void
    {
        foreach (array_reverse($this->financialBefore,true) as $table=>$rows) {
            DB::table($table)->whereNotIn('id',array_column($rows,'id'))->delete();
            foreach ($rows as $row) DB::table($table)->where('id',$row['id'])->update($row);
        }
    }

    protected function paidSource(): array
    {
        return array_replace($this->order,['payment_method'=>'stripe','transaction_id'=>'p0-payment-8001','date_paid_gmt'=>'2026-10-08T12:00:00']);
    }
}

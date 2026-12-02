<?php

namespace App\Http\Controllers\SupportedApi;

use App\Http\Controllers\Controller;
use App\Services\Commands\SaleCommandService;
use Illuminate\Http\Request;

final class SaleCommandController extends Controller
{
    private function scope(Request $request, string $ability): void
    {
        abort_unless($request->user()->tokenCan($ability) && $request->user()->can('sales-add'),403);
    }

    public function capabilities(Request $request)
    {
        $this->scope($request,'capabilities:read');
        return response()->json(['version'=>1,'commands'=>['sale.create.v1'],
            'create_allowed'=>$request->user()->tokenCan('sales:create'),
            'lookup_allowed'=>$request->user()->tokenCan('sales:read'),
            'payment_methods'=>['cash','cheque','deposit'],'sale_statuses'=>['completed'],
            'idempotency'=>'Required Idempotency-Key; same key and normalized intent replays; changed intent conflicts.',
            'limits'=>['lines'=>100,'payments'=>10,'single_business'=>true,'fiscal_phase2'=>false,'gateway_settlement'=>false]]);
    }

    public function store(Request $request, SaleCommandService $commands)
    {
        $this->scope($request,'sales:create');
        $result = $commands->execute($request->all(),$request->user(),'api','user:'.$request->user()->id,(string)$request->header('Idempotency-Key',''));
        return response()->json(['data'=>$result],$result['outcome']==='created'?201:200);
    }

    public function show(Request $request, string $identity, SaleCommandService $commands)
    {
        $this->scope($request,'sales:read');
        return response()->json(['data'=>$commands->lookup($identity,$request->user())]);
    }
}

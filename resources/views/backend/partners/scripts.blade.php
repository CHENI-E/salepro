@php
    $partnerPermissions = app(\App\Services\PermissionService::class)->getAuthenticatedUserPermissions();
    $isCustomer = isset($lims_customer_data);
@endphp
<script>
window.partnerHistoryConfig = {
    labels: @json($partnerLabels),
    kind: @json($isCustomer ? 'sale' : 'purchase'),
    canView: @json(in_array($isCustomer ? 'sales-index' : 'purchases-index', $partnerPermissions, true)),
    canEdit: @json(in_array($isCustomer ? 'sales-edit' : 'purchases-edit', $partnerPermissions, true)),
    transactionBase: @json(url($isCustomer ? 'sales' : 'purchases')),
    invoiceBase: @json(url('sales/gen_invoice')),
    documentBase: @json(asset('documents/'.($isCustomer ? 'sale' : 'purchase'))),
};
</script>
<script src="{{ global_asset('js/partner-history.js') }}"></script>

@php
    $receiptPrice = $item->receipt_discount ?? app(\App\Services\ReceiptDiscountPresenter::class)->line(
        $item, (bool) ($show_item_discounts ?? true), (int) gen_setting()->decimal, empty($receipt_fiscal_snapshot)
    );
    $receiptCurrency = $lims_sale_data->currency->symbol ?? $lims_sale_data->currency->code ?? '$';
@endphp
<div class="receipt-item-pricing">
    <span class="receipt-quantity-price">
        <bdi dir="ltr">{{ $item->qty }}</bdi>
        @if (!empty($item->unit_code))<span class="receipt-unit">{{ $item->unit_code }}</span>@endif
        × <bdi dir="ltr">{{ format_currency($receiptPrice['unit_price'], $receiptCurrency, null, $receiptPrice['unit_price_decimals']) }}</bdi>
    </span>
    <strong class="receipt-line-amount"><bdi dir="ltr">{{ format_currency($item->subtotal, $receiptCurrency) }}</bdi></strong>
</div>
@if ($receiptPrice['show_details'])
    <div class="receipt-item-discounts receipt-secondary">
        @if ($receiptPrice['regular_unit_price'] !== null)
            <span class="receipt-regular-price">
                @include('backend.setting.invoice_setting.partials.discount_label', ['receiptLabelKey' => 'db.receipt_regular_price'])
                <bdi dir="ltr">{{ format_currency($receiptPrice['regular_unit_price'], $receiptCurrency, null, $receiptPrice['regular_price_decimals']) }}</bdi>
                @if (!empty($item->unit_code)) / {{ $item->unit_code }} @endif
            </span>
        @endif
        <span class="receipt-item-saving">
            @include('backend.setting.invoice_setting.partials.discount_label', ['receiptLabelKey' => 'db.receipt_item_savings'])
            <bdi dir="ltr">{{ format_currency($receiptPrice['item_savings'], $receiptCurrency) }}</bdi>
        </span>
    </div>
@endif
@if ($receiptPrice['tax_basis'] !== null)
    <div class="receipt-tax-basis receipt-secondary">
        @include('backend.setting.invoice_setting.partials.discount_label', ['receiptLabelKey' => $receiptPrice['tax_basis'] === 'exclusive' ? 'db.receipt_unit_prices_exclude_tax' : 'db.receipt_unit_prices_include_tax'])
        · @include('backend.setting.invoice_setting.partials.discount_label', ['receiptLabelKey' => 'db.Tax'])
        <bdi dir="ltr">{{ format_currency($receiptPrice['line_tax'], $receiptCurrency) }}</bdi>
    </div>
@elseif (!empty($item->tax_rate))
    <div class="receipt-tax-basis receipt-secondary">
        @include('backend.setting.invoice_setting.partials.discount_label', ['receiptLabelKey' => 'db.Tax'])
        <bdi dir="ltr">{{ $item->tax_rate }}%</bdi>
    </div>
@endif

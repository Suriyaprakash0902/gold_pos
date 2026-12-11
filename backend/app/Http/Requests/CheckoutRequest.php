<?php

namespace App\Http\Requests;

use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // permission enforced in controller/service by action
    }

    public function rules(): array
    {
        $tid = app(TenantContext::class)->tenantId();
        $num = ['nullable', 'numeric', 'min:0', 'max:999999999'];

        return [
            'sale_type' => ['nullable', Rule::in(['standard', 'quick'])],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('tenant_id', $tid)->whereNull('deleted_at')],
            'from_sale_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'valid_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_tag_id' => ['nullable', 'integer'],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.item_name' => ['nullable', 'string', 'max:160'],
            // Quick Sale item that is not in stock (product is created / reused automatically).
            'items.*.new_product' => ['nullable', 'boolean'],
            'items.*.purity_id' => ['nullable', 'integer'],
            'items.*.category_id' => ['nullable', 'integer'],
            'items.*.cost_rate' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'items.*.gross_weight' => $num,
            'items.*.stone_weight' => $num,
            'items.*.other_weight' => $num,
            'items.*.rate' => ['nullable', 'numeric', 'gt:0', 'max:100000000'],
            'items.*.va_type' => ['nullable', Rule::in(['none', 'percent', 'grams', 'fixed'])],
            'items.*.va_value' => $num,
            'items.*.making_type' => ['nullable', Rule::in(['none', 'fixed', 'per_gram', 'percent_metal', 'percent_metal_va'])],
            'items.*.making_value' => $num,
            'items.*.stone_charge' => $num,
            'items.*.hallmark_charge' => $num,
            'items.*.other_charge' => $num,
            'items.*.discount_type' => ['nullable', Rule::in(['none', 'fixed', 'percent'])],
            'items.*.discount_value' => $num,
            'items.*.discount_on' => ['nullable', Rule::in(['total', 'making', 'metal', 'charges'])],
            'exchange_items' => ['nullable', 'array', 'max:30'],
            'exchange_items.*.metal_id' => ['required', 'integer'],
            'exchange_items.*.purity_id' => ['nullable', 'integer'],
            'exchange_items.*.description' => ['nullable', 'string', 'max:200'],
            'exchange_items.*.declared_purity' => ['nullable', 'string', 'max:20'],
            'exchange_items.*.tested_fineness' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'exchange_items.*.gross_weight' => ['required', 'numeric', 'gt:0'],
            'exchange_items.*.stone_weight' => $num,
            'exchange_items.*.other_weight' => $num,
            'exchange_items.*.deduction_type' => ['nullable', Rule::in(['none', 'percent', 'grams'])],
            'exchange_items.*.deduction_value' => $num,
            'exchange_items.*.rate_basis' => ['nullable', Rule::in(['fine', 'purity'])],
            'exchange_items.*.rate' => ['nullable', 'numeric', 'gt:0'],
            'exchange_items.*.testing_charge' => $num,
            'exchange_items.*.melting_charge' => $num,
            'exchange_items.*.other_deduction' => $num,
            'exchange_meta' => ['nullable', 'array'],
            'exchange_meta.id_proof_type' => ['nullable', 'string', 'max:30'],
            'exchange_meta.id_proof_number' => ['nullable', 'string', 'max:40'],
            'exchange_ids' => ['nullable', 'array', 'max:10'],
            'exchange_ids.*' => ['integer'],
            'advance_applied' => $num,
            'chit_ids' => ['nullable', 'array', 'max:10'],
            'chit_ids.*' => ['integer'],
            'payments' => ['nullable', 'array', 'max:10'],
            'payments.*.method' => ['required', Rule::in(['cash', 'card', 'upi', 'bank', 'cheque'])],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'],
            'payments.*.reference_no' => ['nullable', 'string', 'max:80'],
            'allow_credit' => ['boolean'],
            'excess_settlement' => ['nullable', Rule::in(['payout', 'advance'])],
            'approvals' => ['nullable', 'array'],
            'approvals.discount' => ['nullable', 'integer'],
            'approvals.rate_override' => ['nullable', 'integer'],
        ];
    }
}

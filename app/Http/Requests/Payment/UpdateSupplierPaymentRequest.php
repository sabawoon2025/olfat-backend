<?php

namespace App\Http\Requests\Payment;

use App\Enums\Currency;
use App\Enums\PaymentTransactionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSupplierPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'supplier_id' => ['sometimes', 'required', 'exists:suppliers,id'],
            'location_id' => ['sometimes', 'required', 'exists:locations,id'],
            'amount' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'purchase_id' => ['sometimes', 'required', 'exists:purchases,id'],
            'currency' => ['nullable', 'string', Rule::in(Currency::values())],
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'transaction_type' => ['nullable', 'string', Rule::in(PaymentTransactionType::values())],
        ];
    }
}

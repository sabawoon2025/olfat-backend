<?php

namespace App\Http\Requests\Payment;

use App\Enums\Currency;
use App\Enums\PaymentTransactionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCustomerPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'customer_id' => ['sometimes', 'required', 'exists:customers,id'],
            'location_id' => ['sometimes', 'required', 'exists:locations,id'],
            'amount' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'sale_id' => ['sometimes', 'required', 'exists:sales,id'],
            'currency' => ['nullable', 'string', Rule::in(Currency::values())],
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'transaction_type' => ['nullable', 'string', Rule::in(PaymentTransactionType::values())],
        ];
    }
}

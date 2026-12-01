<?php

namespace App\Http\Requests\Stock;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDamagedStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'quantity' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'unit' => ['nullable', 'string', 'max:40'],
            'reason' => ['sometimes', 'required', 'string', 'max:255'],
            'damaged_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ];
    }
}

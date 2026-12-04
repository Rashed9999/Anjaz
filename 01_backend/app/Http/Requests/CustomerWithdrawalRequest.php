<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

final class CustomerWithdrawalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'amount' => ['bail', 'required', 'numeric', 'min:0.01', 'regex:/^\d{1,16}(?:\.\d{1,4})?$/D'],
            'pin' => ['sometimes', 'nullable', 'string', 'digits_between:4,6'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'code' => 'VALIDATION_FAILED',
            'message' => 'بيانات غير صحيحة',
            'errors' => $validator->errors(),
            'meta' => (object) [],
        ], 422));
    }
}

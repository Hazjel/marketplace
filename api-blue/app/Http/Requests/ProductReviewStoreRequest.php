<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProductReviewStoreRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'transaction_id' => 'required|string|exists:transactions,id',
            'product_id' => 'required|string|exists:products,id',
            'rating' => 'required|integer|min:1|max:5',
            'review' => 'nullable|string',
            'is_anonymous' => 'nullable|boolean',
            // The controller stores the uploaded files, so `attachments` must be the
            // file list: a text field of that name would skip the rule below.
            'attachments' => 'nullable|array',
            'attachments.*' => 'nullable|file|mimes:jpg,jpeg,png,mp4,mov|max:10240',
        ];
    }

    public function attributes()
    {
        return [
            'transaction_id' => 'Transaksi',
            'product_id' => 'Produk',
            'rating' => 'Rating',
            'review' => 'Review',
        ];
    }
}

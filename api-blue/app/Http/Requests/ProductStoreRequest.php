<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Rules\CompareAtPrice;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProductStoreRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'store_id' => 'required|exists:stores,id',
            'product_category_id' => [
                'required',
                'exists:product_categories,id',
                function ($attribute, $value, $fail) {
                    $category = ProductCategory::find($value);
                    if ($category && $category->parent_id === null) {
                        $fail('Kategori produk harus memiliki kategori induk.');
                    }
                },
            ],
            'name' => 'required|string|max:255',
            'description' => 'required|string',
            'condition' => 'required|string|in:new,second',
            // Whole rupiah only — App\ValueObjects\Money is scale 0, and a
            // fractional price makes the product un-checkoutable (see
            // api-blue/docs/money-contract.md). weight is not money.
            // With variants, ProductRepository::create() derives price (min)
            // and stock (sum) from them and ignores these two, so the web form
            // (which hides them) need not send them.
            'price' => 'required_without:variants|nullable|integer|min:0|max:'.Product::MAX_PRICE,
            // Display only; checkout always charges price.
            'compare_at_price' => ['nullable', 'integer', 'min:1', 'max:'.Product::MAX_PRICE, new CompareAtPrice],
            'weight' => 'required|numeric|min:0|max:'.Product::MAX_WEIGHT_KG,
            'stock' => 'required_without:variants|nullable|integer|min:0',
            'product_images' => 'required|array',
            'product_images.*.image' => 'required|image|mimes:jpg,jpeg,png|max:2048',
            'product_images.*.is_thumbnail' => 'required|boolean',
            'variants' => 'nullable|array',
            'variants.*.name' => 'required_with:variants|string',
            'variants.*.price' => 'required_with:variants|integer|min:0|max:'.Product::MAX_PRICE,
            'variants.*.compare_at_price' => ['nullable', 'integer', 'min:1', 'max:'.Product::MAX_PRICE, new CompareAtPrice],
            'variants.*.stock' => 'required_with:variants|integer|min:0',
            'variants.*.sku' => 'nullable|string',
            'variants.*.variant_attributes' => 'nullable|array',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'price.max' => 'Harga maksimal Rp1.000.000.000.000.',
            'weight.max' => 'Berat maksimal '.Product::MAX_WEIGHT_KG.' kg (isi dalam kilogram, mis. 0.5 untuk 500 gram).',
            'variants.*.price.max' => 'Harga maksimal Rp1.000.000.000.000.',
            'compare_at_price.max' => 'Harga sebelum diskon maksimal Rp1.000.000.000.000.',
            'variants.*.compare_at_price.max' => 'Harga sebelum diskon maksimal Rp1.000.000.000.000.',
        ];
    }

    public function attributes(): array
    {
        return [
            'store_id' => 'Toko',
            'product_category_id' => 'Kategori Produk',
            'name' => 'Nama',
            'description' => 'Deskripsi',
            'condition' => 'Kondisi',
            'price' => 'Harga',
            'compare_at_price' => 'Harga sebelum diskon',
            'variants.*.compare_at_price' => 'Harga sebelum diskon',
            'weight' => 'Berat',
            'stock' => 'Stok',
            'product_images.*.image' => 'Gambar',
            'product_images.*.is_thumbnail' => 'Gambar Utama',
        ];
    }
}

<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class TransactionStoreRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Diterima demi kompatibilitas client lama, tetapi nilainya
            // diabaikan: TransactionRepository menurunkan pembeli dari sesi
            // dan toko dari produk yang dibeli. Dibiarkan nullable supaya web
            // dan mobile bisa berhenti mengirimnya tanpa jadi breaking change.
            'buyer_id' => 'nullable|exists:buyers,id',
            'store_id' => 'nullable|exists:stores,id',
            'address_id' => 'required|integer',
            'address' => 'required|string|max:1000',
            'city' => 'required|string|max:255',
            'postal_code' => 'required|string|max:255',
            'dest_latitude' => 'nullable|numeric|between:-90,90',
            'dest_longitude' => 'nullable|numeric|between:-180,180',
            'shipping' => 'required|string|max:255',
            'shipping_type' => 'required|string|max:255',
            // Diterima demi kompatibilitas client lama tetapi diabaikan:
            // TransactionRepository menanyakan ulang harganya ke gateway
            // pengiriman. Yang dipercaya dari client hanya PILIHAN kurir
            // (shipping + shipping_type), bukan nominalnya.
            'shipping_cost' => 'nullable|numeric|min:0',
            'products' => 'required|array|min:1',
            'products.*.product_id' => 'required|exists:products,id',
            // exists: tidak bisa dipakai -- varian ada di MongoDB, bukan
            // Postgres. Kepemilikan/stok divalidasi di TransactionRepository
            // (butuh lock+transaksi yang sama dengan pengecekan stok produk).
            'products.*.variant_id' => 'nullable|string|max:255',
            'products.*.qty' => 'required|integer|min:1',
            'voucher_code' => 'nullable|string|max:255|exists:vouchers,code',
            // Pay with Saldo Blukios first; absent (older clients) means no.
            'use_balance' => 'sometimes|boolean',
        ];
    }

    public function attributes()
    {
        return [
            'buyer_id' => 'Pembeli',
            'store_id' => 'Toko',
            'address_id' => 'Alamat',
            'address' => 'Alamat',
            'city' => 'Kota',
            'postal_code' => 'Kode Pos',
            'shipping' => 'Pengiriman',
            'shipping_type' => 'Jenis Pengiriman',
        ];
    }
}

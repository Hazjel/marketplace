<?php

return [
    /*
     * Platform fee yang dipotong dari setiap transaksi seller, dalam basis
     * points (1000 = 10%). Integer — dipakai App\ValueObjects\Money::percentage().
     * Bisa di-override via env ADMIN_FEE_BASIS_POINTS.
     */
    'admin_fee_basis_points' => (int) env('ADMIN_FEE_BASIS_POINTS', 1000),

    /*
     * Biaya layanan flat per checkout yang dibayar pembeli dan disimpan
     * platform (menutup biaya payment gateway). Rupiah bulat; tidak masuk
     * basis fee maupun bagian seller. Override via env BUYER_SERVICE_FEE.
     */
    'buyer_service_fee' => (int) env('BUYER_SERVICE_FEE', 1000),

    /*
     * Minimum jumlah penarikan saldo (dalam rupiah).
     * Default: 50000. Bisa di-override via env MIN_WITHDRAWAL_AMOUNT.
     */
    'min_withdrawal_amount' => (int) env('MIN_WITHDRAWAL_AMOUNT', 50000),

    /*
     * Hari sejak dana pesanan dirilis ke saldo toko sampai dana itu boleh
     * ditarik (WithdrawalRepository::create). Memberi waktu membatalkan hasil
     * pesanan palsu sebelum uangnya keluar. 0 mematikan penahanan. Override
     * via env WITHDRAWAL_HOLD_DAYS.
     */
    'withdrawal_hold_days' => max(0, (int) env('WITHDRAWAL_HOLD_DAYS', 3)),

    /*
     * Hari kalender sejak dibayar sampai penjual wajib menginput resi; lewat
     * itu transaction:cancel-unshipped membatalkan dan merefund pesanan.
     * Minimal 1: env kosong/0/negatif tidak boleh membuat semua pesanan
     * langsung lewat tenggat. Override via env SHIP_DEADLINE_DAYS.
     */
    'ship_deadline_days' => max(1, (int) env('SHIP_DEADLINE_DAYS', 3)),

    /*
     * Public storefront URL (buyer web app), used for absolute links the API
     * hands out, e.g. sitemap.xml. Not the seller app domain.
     */
    'storefront_url' => rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/'),
];

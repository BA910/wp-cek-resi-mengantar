Tags: woocommerce, shipping, mengantar, ongkir, tracking
Requires at least: 5.0
Tested up to: 7.1.5
Stable tag: 1.2.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Buyme a Coffe ! Kopi Kenangan Mantan as always btw...
>> https://huzztip.lol/BA910
>> 
>> <img width="200" height="260" alt="huzztip-qr-ba910" src="https://github.com/user-attachments/assets/664ffc6d-4f33-4bbc-8583-7ba03bc22527" />


# Cek Resi Mengantar (WordPress Plugin)

Plugin WordPress ringan untuk menampilkan halaman pelacakan resi (AWB) dan Order ID publik menggunakan **Mengantar Public API**, dilengkapi penerima **Webhook (HMAC-SHA256)** untuk mencatat riwayat perjalanan paket secara otomatis.

> **Disclaimer:** Ini adalah plugin integrasi tidak resmi (*UNOFFICIAL*) dan tidak berafiliasi langsung dengan mengantar.com

## Fitur
- Form cek resi publik via shortcode `[cek_resi_mengantar]`.
- Pencarian berdasarkan **Nomor Resi (`cnote_no`)** maupun **Order ID**.
- **Keamanan API Key:** Panggilan API diproses lewat backend WordPress (`admin-ajax.php`), sehingga API Key tidak terekspos ke browser pengunjung.
- **Privasi Pembeli:** Nama penerima otomatis disamarkan (contoh: `Siti` menjadi `S***`) dan alamat jalan/nomor HP tidak dikirim ke frontend.
- **Webhook Timeline:** Endpoint REST API (`/wp-json/mengantar/v1/webhook`) dengan verifikasi `X-Signature` (HMAC-SHA256) dan `X-Timestamp` untuk menyimpan riwayat status ke database.

## Cara Instalasi
1. Unduh repositori ini sebagai `.zip` (**Code > Download ZIP**).
2. Di dashboard WordPress, buka **Plugins > Add New > Upload Plugin**, lalu unggah file `.zip` tersebut dan klik **Activate**.
3. Buka **Settings > Cek Resi Mengantar**, masukkan **Mengantar API Key** dan **Webhook Secret Key** Anda.
4. Salin **URL Webhook** yang tertera di halaman pengaturan dan tempelkan ke dashboard Mengantar Anda.
5. Buat halaman baru di WordPress dan masukkan shortcode `[cek_resi_mengantar]`.

## Lisensi
GPLv2 or later

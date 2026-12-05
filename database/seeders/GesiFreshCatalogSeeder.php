<?php

namespace Database\Seeders;

class GesiFreshCatalogSeeder
{
    /**
     * 40 curated products directly observed from https://shopee.co.id/gesifresh
     * (covering bestsellers, fresh fruits/vegetables, tofu/tempe/eggs/fish, slow-moving, and 5 out-of-stock items).
     *
     * @return array<int, array{
     *   item_id: int,
     *   sku: string,
     *   name: string,
     *   price: int,
     *   orig_price: int,
     *   sold: int,
     *   rating: float|null,
     *   stock: int,
     *   monthly_weight: int
     * }>
     */
    public static function items(): array
    {
        $raw = [
            // 1-10: Produk Terlaris & Buah Unggulan
            ['Jeruk Wogan/ Wokam (Jeruk Impor Mandarin premium)', 30250, 175, 4.9, 52, true, 21, 302500],
            ['Ubi Cilembu Matang (oven) 1 kg', 24506, 134, 5.0, 35, false, 21],
            ['Mangga Harumanis Fresh', 17750, 181, 4.9, 50, false, 19],
            ['Aneka Cabe Rawit Cabe Keriting Cabe Hijau Cabe Lalap', 8950, 86, 4.8, 55, false, 18],
            ['Mangga Kiojay MATENG (khusus instan)', 16400, 101, 4.9, 30, false, 17],
            ['Mangga Kiojay Fresh Premium 500-800 gram | Mangga Rujak Thailand', 21000, 690, 4.8, 60, true, 17],
            ['Alpukat mentega | alpukat Lokal Fresh 1 kg isi 3-4 buah', 20200, 1000, 4.7, 48, false, 15],
            ['Jeruk Santang madu Fresh 1 kg', 40000, 204, 5.0, 45, false, 10],
            ['Nangka Kupas Fresh 1 Pack', 26540, 186, 4.9, 24, false, 9],
            ['Pisang Ambon Cavendish Fresh', 28645, 141, 5.0, 26, false, 8],

            // 11-20: Buah Populer Lainnya
            ['Salak Pondoh 1 Kg 500 Gram Kualitas Super Manis', 15846, 143, 5.0, 48, false, 7],
            ['Mangga Madu Manis Fresh Manalagi 1 Kg 500 Gram', 20500, 140, 4.6, 30, false, 7],
            ['Anggur Hijau Muscat | Anggur Hijau Fresh | Khusus Instan', 53500, 127, 4.9, 22, false, 6],
            ['Buah Naga Merah Fresh 1 kg', 35211, 121, 5.0, 34, false, 6],
            ['Jambu Kristal Fresh 1 kg', 20256, 118, 4.9, 40, false, 6],
            ['Pisang Emas 1 Sisir Fresh', 27450, 113, 5.0, 21, false, 5],
            ['Nanas Manis Fresh | Kupas Tidak Kupas', 21999, 110, 4.9, 28, false, 5],
            ['Jeruk Malang Manis | Jeruk Lokal Manis Fresh', 20540, 106, 5.0, 36, false, 5],
            ['Buah Manggis Fresh', 29458, 100, 5.0, 32, false, 5],
            ['Pisang Rojo 1 Sisir Pisang Raja Fresh', 44225, 69, 5.0, 18, false, 4],

            // 21-30: Susu, Olahan Kedelai, Telur & Protein Segar
            ['Telur Ayam Kampung Mentah fresh Butiran | Telur Ayam kampung Organik', 5585, 107, 5.0, 120, false, 8],
            ['Tempe Daun Segar Kualitas Premium dari bahan Alami', 12000, 65, 5.0, 42, false, 5],
            ['Tahu Bulat mentah tinggal goreng isi 10 pcs (khusus Instan)', 9985, 64, 5.0, 30, false, 5],
            ['Tahu Susu 1 Pack', 19985, 63, 5.0, 25, false, 4],
            ['Telur Ayam Negeri Premium Fresh Grosir 1 Kg', 15500, 53, 5.0, 45, false, 4],
            ['Telur Omega 3 EGG isi 10 butir (KHUSUS INSTAN)', 44865, 56, 4.4, 22, false, 4],
            ['Tahu Putih Kedelai Asli', 10985, 32, 5.0, 28, false, 3],
            ['Ayam ungkep Bumbu lengkuas isi 4-5 potong | Khusus Instan', 47999, 36, 4.8, 15, false, 3],
            ['Lele Marinasi isi 5 potong | Khusus Instan', 37985, 32, 5.0, 18, false, 3],
            ['Ikan Nila Marinasi isi 4 potong | Khusus Instan', 39999, 32, 5.0, 15, false, 3],

            // 31-35: Sayur, Bumbu, & Item Terjual Sedikit / 0 Terjual
            ['Brokoli Hijau Kualitas Premium Hasil Dari Petani', 18659, 93, 4.8, 30, false, 5],
            ['Paket Mix Bawang Merah Bawang Putih', 12950, 58, 5.0, 40, false, 4],
            ['Paket Bumbu Dapur Komplit Laos Sereh Kunyit Jahe Kencur Daun Jeruk Daun Salam', 7580, 33, 4.9, 44, false, 2],
            ['Jeruk Sunkist Fresh', 29513, 6, 5.0, 20, false, 1],
            ['Tahu coklat 1 bungkus 6-7 pcs', 9850, 0, null, 25, false, 0],

            // 36-40: Produk Habis / Out-of-Stock (HABIS)
            ['Stroberi Jumbo Fresh Strawberry Premium 2 Baris Mika i', 29250, 889, 4.9, 0, false, 0],
            ['Duku Palembang Manis Fresh', 26250, 77, 5.0, 0, false, 0],
            ['Lychee Manis / Buah Leci manis Fresh', 55750, 46, 5.0, 0, false, 0],
            ['Pear Jambu / Pear Packham / Pir Hijau Fresh', 29999, 27, 4.8, 0, false, 0],
            ['DIMSUM ISI 50 TOPPING MIX FREE SAOS FRESH BARU ki', 119000, 1, 5.0, 0, false, 0],
        ];

        $items = [];
        foreach ($raw as $index => $row) {
            $seq = $index + 1;
            $price = (int) $row[1];

            $items[] = [
                'item_id' => 2000000 + $seq,
                'sku' => sprintf('GF-%03d', $seq),
                'name' => $row[0],
                'price' => $price,
                'orig_price' => $row[7] ?? $price,
                'sold' => (int) $row[2],
                'rating' => $row[3],
                'stock' => (int) $row[4],
                'monthly_weight' => (int) $row[6],
            ];
        }

        return $items;
    }
}

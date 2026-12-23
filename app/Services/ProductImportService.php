<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Smalot\PdfParser\Parser;

class ProductImportService
{
    /**
     * Find an active product matching either custom_code (priority) or server_code case-insensitively.
     */
    public function findByCode(User $user, string $code): ?Product
    {
        $clean = mb_strtolower(trim($code));
        if ($clean === '') {
            return null;
        }

        $byCustom = Product::where('user_id', $user->id)
            ->where('is_active', true)
            ->whereRaw('LOWER(custom_code) = ?', [$clean])
            ->first();

        if ($byCustom) {
            return $byCustom;
        }

        return Product::where('user_id', $user->id)
            ->where('is_active', true)
            ->whereRaw('LOWER(server_code) = ?', [$clean])
            ->first();
    }

    /**
     * Parse an OrderKuota price list PDF file and upsert into the user's products table.
     * Existing custom_code and sell_price values are always preserved on re-import.
     *
     * @return array{imported: int, updated: int, total: int, skipped: int}
     */
    public function importFromPdf(User $user, string $filePath): array
    {
        if (! is_file($filePath)) {
            throw new RuntimeException('File PDF daftar harga tidak ditemukan.');
        }

        $previousMemoryLimit = ini_get('memory_limit');
        @ini_set('memory_limit', '512M');

        try {
            $parser = new Parser;
            $pdf = $parser->parseFile($filePath);
            $rawText = $pdf->getText();
        } finally {
            if (is_string($previousMemoryLimit) && $previousMemoryLimit !== '') {
                @ini_set('memory_limit', $previousMemoryLimit);
            }
        }

        [$rows, $skipped] = $this->parsePdfText($rawText);

        if ($rows === []) {
            throw new RuntimeException('Tidak ada baris produk berformat "[KODE] [NAMA] Rp [HARGA]" yang ditemukan di PDF.');
        }

        $imported = 0;
        $updated = 0;

        DB::transaction(function () use ($user, $rows, &$imported, &$updated): void {
            $existing = Product::where('user_id', $user->id)
                ->get(['id', 'server_code', 'category_group', 'name', 'cost_price', 'is_active'])
                ->keyBy(fn (Product $p) => mb_strtoupper($p->server_code));

            $now = now();
            $toInsert = [];

            foreach ($rows as $row) {
                $key = mb_strtoupper($row['server_code']);
                $found = $existing->get($key);

                if ($found) {
                    if (
                        $found->category_group !== $row['category_group']
                        || $found->name !== $row['name']
                        || (int) $found->cost_price !== $row['cost_price']
                        || ! $found->is_active
                    ) {
                        Product::whereKey($found->id)->update([
                            'category_group' => $row['category_group'],
                            'name' => $row['name'],
                            'cost_price' => $row['cost_price'],
                            'is_active' => true,
                            'updated_at' => $now,
                        ]);
                        $updated++;
                    }
                } else {
                    $toInsert[] = [
                        'user_id' => $user->id,
                        'server_code' => $row['server_code'],
                        'custom_code' => null,
                        'category_group' => $row['category_group'],
                        'name' => $row['name'],
                        'cost_price' => $row['cost_price'],
                        'sell_price' => null,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $imported++;
                }
            }

            foreach (array_chunk($toInsert, 400) as $chunk) {
                Product::insert($chunk);
            }
        });

        return [
            'imported' => $imported,
            'updated' => $updated,
            'total' => count($rows),
            'skipped' => $skipped,
        ];
    }

    /**
     * Parse raw text extracted from an OrderKuota price list PDF into normalized product rows.
     *
     * @return array{0: list<array{server_code: string, category_group: string, name: string, cost_price: int}>, 1: int}
     */
    public function parsePdfText(string $rawText): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $rawText) ?: [];
        $currentCategory = 'Produk Konter';
        $byCode = [];
        $skipped = 0;

        foreach ($lines as $rawLine) {
            $line = trim((string) $rawLine);
            if ($line === '' || $line === 'Daftar Harga' || str_starts_with($line, 'Powered by TCPDF')) {
                continue;
            }

            // Skip header rows or bare page numbers
            if (preg_match('/^(?:Hal|Halaman|Page)?\s*\d+(?:\s*\/\s*\d+)?$/i', $line)) {
                continue;
            }

            if (preg_match('/^(?:Kode|Code)\s+(?:Nama|Produk)/i', $line)) {
                continue;
            }

            if (preg_match('/Rp\s*-?[\d.]+$/', $line)) {
                $parsed = $this->parseProductLine($line);
                if ($parsed === null) {
                    $skipped++;
                    continue;
                }

                [$code, $name, $price] = $parsed;
                $upperCode = mb_strtoupper($code);
                $byCode[$upperCode] = [
                    'server_code' => $upperCode,
                    'category_group' => $currentCategory,
                    'name' => $name,
                    'cost_price' => $price,
                ];

                continue;
            }

            // Non-product lines represent section / operator headings (e.g. "Axis", "Data Tsel Jabar")
            if (mb_strlen($line) <= 80) {
                $currentCategory = preg_replace('/\s+/', ' ', $line) ?? $line;
            }
        }

        return [array_values($byCode), $skipped];
    }

    /**
     * Extract [server_code, name, cost_price] from a single PDF product line.
     *
     * @return ?array{0: string, 1: string, 2: int}
     */
    private function parseProductLine(string $line): ?array
    {
        $matches = [];
        $matched = preg_match('/^([A-Z0-9][A-Z0-9._-]{0,39})\t+(.+?)\s+Rp\s*(-?[\d.]+)$/i', $line, $matches)
            || preg_match('/^([A-Z0-9][A-Z0-9._-]{1,29})\s+(.+?)\s+Rp\s*(-?[\d.]+)$/', $line, $matches)
            || preg_match('/^([A-Z0-9._-]{2,25}?)(?=\(|[A-Z][a-z]|\d+[.,]\d+\s?(?:GB|MB))\s*(.+?)\s+Rp\s*(-?[\d.]+)$/', $line, $matches)
            || preg_match('/^([A-Z0-9._-]{2,15}?)(\d+[.,]\d+GB.+?)\s+Rp\s*(-?[\d.]+)$/', $line, $matches);

        if (! $matched) {
            return null;
        }

        $code = trim($matches[1]);
        $name = trim(preg_replace('/\s+/', ' ', $matches[2]) ?? $matches[2]);
        $priceRaw = str_replace('.', '', $matches[3]);
        $price = (int) $priceRaw;

        if ($code === '' || $name === '') {
            return null;
        }

        return [$code, $name, $price];
    }
}

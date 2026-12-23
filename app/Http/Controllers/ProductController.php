<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\ProductImportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class ProductController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'category' => (string) $request->query('category', 'all'),
            'price_status' => (string) $request->query('price_status', 'all'),
        ];

        $query = Product::query()->where('user_id', $user->id);

        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function (Builder $q) use ($term): void {
                $q->where('server_code', 'like', $term)
                    ->orWhere('custom_code', 'like', $term)
                    ->orWhere('name', 'like', $term)
                    ->orWhere('category_group', 'like', $term);
            });
        }

        if ($filters['category'] !== 'all' && $filters['category'] !== '') {
            $query->where('category_group', $filters['category']);
        }

        if ($filters['price_status'] === 'priced') {
            $query->whereNotNull('sell_price');
        } elseif ($filters['price_status'] === 'unpriced') {
            $query->whereNull('sell_price');
        } elseif ($filters['price_status'] === 'custom') {
            $query->whereNotNull('custom_code')->where('custom_code', '!=', '');
        }

        $products = $query
            ->orderByRaw('CASE WHEN custom_code IS NOT NULL AND custom_code != "" THEN 0 ELSE 1 END')
            ->orderBy('category_group')
            ->orderBy('server_code')
            ->paginate(25)
            ->withQueryString();

        $categories = Product::where('user_id', $user->id)
            ->whereNotNull('category_group')
            ->where('category_group', '!=', '')
            ->distinct()
            ->orderBy('category_group')
            ->pluck('category_group');

        $stats = [
            'total' => Product::where('user_id', $user->id)->count(),
            'priced' => Product::where('user_id', $user->id)->whereNotNull('sell_price')->count(),
            'custom_codes' => Product::where('user_id', $user->id)->whereNotNull('custom_code')->where('custom_code', '!=', '')->count(),
            'categories' => $categories->count(),
        ];

        return view('products.index', [
            'user' => $user,
            'filters' => $filters,
            'products' => $products,
            'categories' => $categories,
            'stats' => $stats,
        ]);
    }

    public function searchJson(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = trim((string) $request->query('q', ''));
        $limit = min(20, max(5, (int) $request->query('limit', 12)));

        $items = Product::where('user_id', $user->id)
            ->where('is_active', true)
            ->when($q !== '', function (Builder $builder) use ($q): void {
                $like = '%'.$q.'%';
                $builder->where(function (Builder $sub) use ($like): void {
                    $sub->where('custom_code', 'like', $like)
                        ->orWhere('server_code', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('category_group', 'like', $like);
                });
            })
            ->when($q === '', fn (Builder $b) => $b->whereNotNull('sell_price'))
            ->orderByRaw('CASE WHEN LOWER(custom_code) = ? OR LOWER(server_code) = ? THEN 0 ELSE 1 END', [mb_strtolower($q), mb_strtolower($q)])
            ->orderByRaw('CASE WHEN sell_price IS NOT NULL THEN 0 ELSE 1 END')
            ->orderBy('server_code')
            ->limit($limit)
            ->get(['id', 'server_code', 'custom_code', 'category_group', 'name', 'cost_price', 'sell_price']);

        return response()->json([
            'products' => $items->map(fn (Product $p) => [
                'id' => $p->id,
                'server_code' => $p->server_code,
                'custom_code' => $p->custom_code,
                'active_code' => $p->activeCode(),
                'category_group' => $p->category_group,
                'name' => $p->name,
                'cost_price' => $p->cost_price,
                'sell_price' => $p->sell_price,
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $userId = $request->user()->id;

        $validated = $request->validate([
            'server_code' => [
                'required',
                'string',
                'max:40',
                'regex:/^[A-Za-z0-9._-]+$/',
                Rule::unique('products', 'server_code')->where('user_id', $userId),
            ],
            'custom_code' => [
                'nullable',
                'string',
                'max:40',
                'regex:/^[A-Za-z0-9._-]+$/',
                Rule::unique('products', 'custom_code')->where('user_id', $userId),
            ],
            'category_group' => ['nullable', 'string', 'max:120'],
            'name' => ['required', 'string', 'max:255'],
            'cost_price' => ['required', 'integer'],
            'sell_price' => ['nullable', 'integer', 'min:0'],
        ], [
            'server_code.unique' => 'Kode server tersebut sudah ada.',
            'custom_code.unique' => 'Kode singkat custom tersebut sudah dipakai produk lain.',
            'server_code.regex' => 'Kode hanya boleh huruf, angka, titik, garis bawah, atau strip.',
            'custom_code.regex' => 'Kode singkat hanya boleh huruf, angka, titik, garis bawah, atau strip.',
        ]);

        $customCode = trim((string) ($validated['custom_code'] ?? ''));

        $product = Product::create([
            'user_id' => $userId,
            'server_code' => mb_strtoupper(trim($validated['server_code'])),
            'custom_code' => $customCode !== '' ? mb_strtoupper($customCode) : null,
            'category_group' => trim((string) ($validated['category_group'] ?? '')) ?: 'Produk Konter',
            'name' => trim($validated['name']),
            'cost_price' => (int) $validated['cost_price'],
            'sell_price' => isset($validated['sell_price']) && $validated['sell_price'] !== '' ? (int) $validated['sell_price'] : null,
            'is_active' => true,
        ]);

        return redirect()
            ->route('products.index', $request->only(['q', 'category', 'price_status']))
            ->with('status_product', "Produk \"{$product->activeCode()} · {$product->name}\" berhasil ditambahkan.");
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        if ($product->user_id !== $request->user()->id) {
            abort(403);
        }

        $userId = $request->user()->id;

        $validated = $request->validate([
            'custom_code' => [
                'nullable',
                'string',
                'max:40',
                'regex:/^[A-Za-z0-9._-]+$/',
                Rule::unique('products', 'custom_code')
                    ->where('user_id', $userId)
                    ->ignore($product->id),
            ],
            'category_group' => ['nullable', 'string', 'max:120'],
            'name' => ['required', 'string', 'max:255'],
            'cost_price' => ['required', 'integer'],
            'sell_price' => ['nullable', 'integer', 'min:0'],
        ], [
            'custom_code.unique' => 'Kode singkat custom tersebut sudah dipakai produk lain.',
            'custom_code.regex' => 'Kode singkat hanya boleh huruf, angka, titik, garis bawah, atau strip (tanpa spasi).',
        ]);

        $customCode = trim((string) ($validated['custom_code'] ?? ''));

        $product->update([
            'custom_code' => $customCode !== '' ? mb_strtoupper($customCode) : null,
            'category_group' => trim((string) ($validated['category_group'] ?? '')) ?: $product->category_group,
            'name' => trim($validated['name']),
            'cost_price' => (int) $validated['cost_price'],
            'sell_price' => array_key_exists('sell_price', $validated) && $validated['sell_price'] !== null && $validated['sell_price'] !== ''
                ? (int) $validated['sell_price']
                : null,
        ]);

        return redirect()
            ->back()
            ->with('status_product', "Produk \"{$product->server_code}\" diperbarui (kode aktif WA: {$product->activeCode()}).");
    }

    public function bulkMarkup(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'category_group' => ['required', 'string', 'max:120'],
            'markup_amount' => ['required', 'integer', 'min:0', 'max:1000000'],
            'round_to' => ['nullable', Rule::in(['0', '500', '1000'])],
            'only_unpriced' => ['nullable', 'boolean'],
        ]);

        $query = Product::where('user_id', $request->user()->id)
            ->where('cost_price', '>', 0);

        if ($validated['category_group'] !== '__ALL__') {
            $query->where('category_group', $validated['category_group']);
        }

        if ($request->boolean('only_unpriced')) {
            $query->whereNull('sell_price');
        }

        $markup = (int) $validated['markup_amount'];
        $roundTo = (int) ($validated['round_to'] ?? 0);
        $updated = 0;

        foreach ($query->get(['id', 'cost_price']) as $item) {
            $rawSell = (int) $item->cost_price + $markup;
            if ($roundTo > 0) {
                $rawSell = (int) (ceil($rawSell / $roundTo) * $roundTo);
            }
            Product::whereKey($item->id)->update(['sell_price' => $rawSell]);
            $updated++;
        }

        $scopeLabel = $validated['category_group'] === '__ALL__' ? 'semua kategori' : $validated['category_group'];

        return redirect()
            ->back()
            ->with('status_product', "Harga jual untuk {$updated} produk ({$scopeLabel}) berhasil diatur (+Rp ".number_format($markup, 0, ',', '.').').');
    }

    public function bulkDestroy(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'product_ids' => ['nullable', 'array', 'min:1'],
            'product_ids.*' => ['integer'],
            'target_category' => ['required_without:product_ids', 'nullable', 'string', 'max:120'],
            'preserve_custom' => ['nullable', 'boolean'],
        ], [
            'product_ids.min' => 'Centang minimal 1 produk yang ingin dihapus.',
            'target_category.required_without' => 'Pilih kategori atau centang produk yang ingin dihapus.',
        ]);

        if (! empty($validated['product_ids'])) {
            $deleted = Product::where('user_id', $request->user()->id)
                ->whereIn('id', $validated['product_ids'])
                ->delete();

            return redirect()
                ->route('products.index', $request->only(['q', 'category', 'price_status']))
                ->with('status_product', "Berhasil menghapus {$deleted} produk yang dipilih. Riwayat transaksi lama tetap aman.");
        }

        $query = Product::where('user_id', $request->user()->id);
        $target = (string) $validated['target_category'];

        if ($target !== '__ALL__') {
            $query->where('category_group', $target);
        }

        if ($request->boolean('preserve_custom')) {
            $query->where(function (Builder $q): void {
                $q->whereNull('custom_code')->orWhere('custom_code', '');
            })->whereNull('sell_price');
        }

        $deleted = $query->delete();
        $scopeLabel = $target === '__ALL__' ? 'semua kategori' : "kategori \"{$target}\"";

        return redirect()
            ->route('products.index')
            ->with('status_product', "Berhasil menghapus {$deleted} produk ({$scopeLabel}). Riwayat transaksi lama tetap aman.");
    }

    public function importPdf(Request $request, ProductImportService $importer): RedirectResponse
    {
        $request->validate([
            'price_pdf' => ['required', 'file', 'mimes:pdf', 'max:15360'],
        ], [
            'price_pdf.required' => 'Pilih file PDF daftar harga terlebih dahulu.',
            'price_pdf.mimes' => 'File harus berformat PDF (.pdf).',
            'price_pdf.max' => 'Ukuran file PDF maksimal 15 MB.',
        ]);

        try {
            $path = $request->file('price_pdf')->getRealPath();
            if (! $path) {
                throw new \RuntimeException('Gagal membaca file PDF yang diunggah.');
            }

            $result = $importer->importFromPdf($request->user(), $path);
        } catch (Throwable $e) {
            return redirect()
                ->back()
                ->withErrors(['price_pdf' => 'Gagal mengimpor PDF: '.$e->getMessage()]);
        }

        return redirect()
            ->route('products.index')
            ->with('status_product', sprintf(
                'Impor PDF selesai! %d produk baru ditambahkan, %d diperbarui (total terbaca %d produk). Kode custom & harga jual lama tetap aman.',
                $result['imported'],
                $result['updated'],
                $result['total']
            ));
    }

    public function destroy(Request $request, Product $product): RedirectResponse
    {
        if ($product->user_id !== $request->user()->id) {
            abort(403);
        }

        $code = $product->activeCode();
        $product->delete();

        return redirect()
            ->back()
            ->with('status_product', "Produk \"{$code}\" dihapus dari katalog.");
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Models\Category;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CategoryBudgetController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $month = (string) $request->query('month', now()->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = now()->format('Y-m');
        }

        $monthStart = CarbonImmutable::createFromFormat('Y-m', $month)->startOfMonth();
        $monthEnd = $monthStart->endOfMonth();

        $categories = $user->categories()
            ->withCount('transactions')
            ->get();

        $spentByCategory = $user->transactions()
            ->where('type', 'expense')
            ->whereBetween('transacted_at', [$monthStart, $monthEnd])
            ->selectRaw('category_id, COALESCE(SUM(amount), 0) as total_spent, COUNT(*) as tx_count')
            ->groupBy('category_id')
            ->get()
            ->keyBy('category_id');

        $budgets = $user->budgets()
            ->with('category')
            ->where('month', $month)
            ->get()
            ->filter(fn (Budget $b) => $b->category !== null)
            ->map(function (Budget $b) use ($spentByCategory) {
                $stat = $spentByCategory->get($b->category_id);
                $spent = (int) ($stat->total_spent ?? 0);
                $limit = max(1, (int) $b->limit_amount);

                return [
                    'budget' => $b,
                    'spent' => $spent,
                    'pct' => (int) min(100, round(($spent / $limit) * 100)),
                    'count' => (int) ($stat->tx_count ?? 0),
                ];
            })
            ->values();

        return view('categories.index', [
            'user' => $user,
            'month' => $month,
            'monthLabel' => $monthStart->translatedFormat('F Y'),
            'categories' => $categories,
            'konterCategories' => $categories->where('scope', 'konter')->values(),
            'pribadiCategories' => $categories->where('scope', 'pribadi')->values(),
            'expenseCategories' => $categories->where('type', 'expense')->values(),
            'budgets' => $budgets,
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'scope' => ['required', Rule::in(['pribadi', 'konter'])],
            'type' => ['required', Rule::in(['expense', 'income', 'sale', 'transfer'])],
            'keywords_text' => ['nullable', 'string', 'max:300'],
        ], [
            'name.required' => 'Nama kategori wajib diisi.',
        ]);

        $nextOrder = ((int) $user->categories()->max('sort_order')) + 1;

        $category = Category::create([
            'user_id' => $user->id,
            'name' => trim($validated['name']),
            'scope' => $validated['scope'],
            'type' => $validated['type'],
            'keywords' => $this->parseKeywords($validated['keywords_text'] ?? ''),
            'sort_order' => $nextOrder,
        ]);

        return redirect()
            ->route('categories.index')
            ->with('status_category', "Kategori \"{$category->name}\" berhasil ditambahkan.");
    }

    public function updateCategory(Request $request, Category $category): RedirectResponse
    {
        if ($category->user_id !== $request->user()->id) {
            abort(403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'scope' => ['required', Rule::in(['pribadi', 'konter'])],
            'type' => ['required', Rule::in(['expense', 'income', 'sale', 'transfer'])],
            'keywords_text' => ['nullable', 'string', 'max:300'],
        ]);

        $category->update([
            'name' => trim($validated['name']),
            'scope' => $validated['scope'],
            'type' => $validated['type'],
            'keywords' => $this->parseKeywords($validated['keywords_text'] ?? ''),
        ]);

        return redirect()
            ->route('categories.index')
            ->with('status_category', "Kategori \"{$category->name}\" diperbarui.");
    }

    public function destroyCategory(Request $request, Category $category): RedirectResponse
    {
        if ($category->user_id !== $request->user()->id) {
            abort(403);
        }

        $name = $category->name;
        $category->delete();

        return redirect()
            ->route('categories.index')
            ->with('status_category', "Kategori \"{$name}\" dihapus.");
    }

    public function upsertBudget(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'category_id' => [
                'required',
                Rule::exists('categories', 'id')->where('user_id', $user->id),
            ],
            'month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'limit_amount' => ['required', 'integer', 'min:1000'],
        ], [
            'limit_amount.required' => 'Nominal batas anggaran wajib diisi.',
            'limit_amount.min' => 'Nominal batas anggaran minimal Rp 1.000.',
        ]);

        $budget = Budget::updateOrCreate(
            [
                'user_id' => $user->id,
                'category_id' => (int) $validated['category_id'],
                'month' => $validated['month'],
            ],
            [
                'limit_amount' => (int) $validated['limit_amount'],
            ]
        );

        $catName = $budget->category?->name ?? 'Kategori';

        return redirect()
            ->route('categories.index', ['month' => $validated['month']])
            ->with('status_budget', "Batas anggaran \"{$catName}\" bulan {$validated['month']} disimpan.");
    }

    public function destroyBudget(Request $request, Budget $budget): RedirectResponse
    {
        if ($budget->user_id !== $request->user()->id) {
            abort(403);
        }

        $month = $budget->month;
        $budget->delete();

        return redirect()
            ->route('categories.index', ['month' => $month])
            ->with('status_budget', 'Batas anggaran dihapus.');
    }

    /**
     * @return list<string>
     */
    private function parseKeywords(string $raw): array
    {
        return collect(preg_split('/[,\n;]+/', mb_strtolower($raw)) ?: [])
            ->map(fn (string $v) => trim($v))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OperationalExpense;
use App\Services\Shopee\ActiveShopResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseController extends Controller
{
    public function __construct(
        private readonly ActiveShopResolver $shopResolver,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $shop = $this->shopResolver->resolve();
        $category = trim((string) $request->query('category', ''));

        $expenses = OperationalExpense::query()
            ->where('shopee_shop_id', $shop->id)
            ->when($category !== '' && $category !== 'ALL', fn ($q) => $q->where('category', $category))
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->get();

        $totalsByCategory = OperationalExpense::query()
            ->where('shopee_shop_id', $shop->id)
            ->selectRaw('category, SUM(amount) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        return response()->json([
            'expenses' => $expenses,
            'totals_by_category' => $totalsByCategory,
            'grand_total' => round((float) $expenses->sum('amount'), 2),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'expense_date' => ['required', 'date'],
            'category' => ['required', 'in:ads,salary,rent,packaging_bulk,other'],
            'amount' => ['required', 'numeric', 'min:1'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $shop = $this->shopResolver->resolve();

        $expense = OperationalExpense::query()->create([
            'shopee_shop_id' => $shop->id,
            'expense_date' => $validated['expense_date'],
            'category' => $validated['category'],
            'amount' => $validated['amount'],
            'description' => $validated['description'] ?? null,
            'created_by' => $request->user()?->id,
        ]);

        return response()->json([
            'message' => 'Biaya operasional berhasil dicatat.',
            'expense' => $expense,
        ], 201);
    }

    public function destroy(OperationalExpense $expense): JsonResponse
    {
        $expense->delete();

        return response()->json([
            'message' => 'Catatan biaya berhasil dihapus.',
        ]);
    }
}

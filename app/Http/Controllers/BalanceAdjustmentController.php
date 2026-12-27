<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Support\AppTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BalanceAdjustmentController extends Controller
{
    public function index(Account $account): JsonResponse
    {
        abort_unless($account->isRegularAccount(), 404);

        $today = AppTime::now();
        $history = $account->adjustments()->latest('id')->get()->map(fn ($entry) => [
            'id' => $entry->id,
            'createdAt' => $entry->created_at->setTimezone($today->timezone)->format('Y-m-d H:i'),
            'before' => $entry->balance_before,
            'after' => round($entry->balance_before + $entry->amount, 8),
            'amount' => $entry->amount,
            'comment' => $entry->comment,
        ]);

        return response()->json([
            'date' => $today->toDateString(),
            'balance' => $account->calculateRegularBalance($today->copy()->addDay()->toDateString()),
            'history' => $history,
        ]);
    }

    public function store(Request $request, Account $account): JsonResponse
    {
        abort_unless($account->isRegularAccount(), 404);

        $decimals = $account->currency->decimals;
        $data = $request->validate([
            'balance' => ['required', 'numeric', "decimal:0,$decimals", 'min:0', 'max:99999999999999.99'],
            'expected_balance' => ['required', 'numeric'],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        return DB::transaction(function () use ($account, $data) {
            $locked = Account::regularAccounts()->lockForUpdate()->findOrFail($account->id);
            $today = AppTime::now();
            $before = $locked->calculateRegularBalance($today->copy()->addDay()->toDateString());

            if ($before !== round((float) $data['expected_balance'], 8)) {
                return response()->json(['message' => 'Balance changed. Review the updated balance and try again.'], 409);
            }

            $amount = round((float) $data['balance'] - $before, 8);
            if ($amount == 0) {
                throw ValidationException::withMessages(['balance' => 'The balance is already up to date.']);
            }

            $locked->adjustments()->create([
                'date' => $today->toDateString(),
                'balance_before' => $before,
                'amount' => $amount,
                'comment' => $data['comment'] ?? null,
            ]);

            return response()->json(null, 201);
        });
    }
}

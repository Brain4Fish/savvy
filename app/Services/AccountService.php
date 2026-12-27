<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BalanceAdjustment;
use App\Models\Currency;
use App\Support\AppTime;
use Illuminate\Database\Eloquent\Collection;

class AccountService
{
    public function getAll(bool $onlyActive = false, bool $excludeDebts = false): Collection
    {
        $query = Account::with('currency');

        if ($onlyActive) {
            $query->where('is_active', true);
        }

        if ($excludeDebts) {
            $query->regularAccounts();
        }

        return $query->get()->each(fn (Account $account) => $this->loadBalance($account));
    }

    public function findOrFail(int $id): Account
    {
        $account = Account::with('currency')->findOrFail($id);

        return $this->loadBalance($account);
    }

    public function create(array $data): Account
    {
        $account = Account::create($data);
        $account->load('currency');

        return $this->loadBalance($account);
    }

    public function update(Account $account, array $data): Account
    {
        $account->update($data);
        $account->load('currency');

        return $this->loadBalance($account);
    }

    public function delete(Account $account): void
    {
        if ($account->transactions()->exists()) {
            throw new \DomainException('Cannot delete account that has transactions.');
        }

        $account->delete();
    }

    public function getBalanceHistory(string $startDate, string $endDate): array
    {
        $baseCurrency = Currency::getBase();
        if (! $baseCurrency) {
            return ['dates' => [], 'series' => [], 'currency' => '$', 'decimals' => 2];
        }

        $decimals = $baseCurrency->decimals;

        $accounts = Account::with('currency')
            ->where('is_active', true)
            ->regularAccounts()
            ->get();
        $accountIds = $accounts->pluck('id')->toArray();

        // Calculate initial balance before start date for each account
        $runningBalances = [];
        foreach ($accounts as $account) {
            $runningBalances[$account->id] = $account->calculateRegularBalance($startDate);
        }

        // Get all transactions in the date range for active accounts
        // Use Carbon dates to handle datetime fields properly
        $end = \Carbon\Carbon::parse($endDate)->endOfDay();

        $transactions = \App\Models\Transaction::whereBetween('date', [$startDate, $end])
            ->where(function ($query) use ($accountIds) {
                $query->whereIn('account_id', $accountIds)
                    ->orWhereIn('to_account_id', $accountIds);
            })
            ->orderBy('date')
            ->get();

        // Group transactions by date string
        $transactionsByDate = $transactions->groupBy(fn ($t) => $t->date->format('Y-m-d'));

        $adjustmentsByDate = BalanceAdjustment::whereIn('account_id', $accountIds)
            ->whereBetween('date', [$startDate, $endDate])
            ->orderBy('id')
            ->get()
            ->groupBy('date');

        // Generate all dates in range
        $dates = [];
        $current = new \DateTime($startDate);
        $end = new \DateTime($endDate);

        while ($current <= $end) {
            $dates[] = $current->format('Y-m-d');
            $current->modify('+1 day');
        }

        // Initialize series data for each account + total
        $seriesData = [];
        foreach ($accounts as $account) {
            $seriesData[$account->id] = [
                'name' => $account->name,
                'type' => $account->type,
                'adjustments' => [],
                'currencyCode' => $account->currency->code,
                'decimals' => $account->currency->decimals,
                'data' => [],
            ];
        }
        $totalData = [];

        foreach ($dates as $date) {
            foreach ($adjustmentsByDate->get($date, []) as $adjustment) {
                $id = $adjustment->account_id;
                $runningBalances[$id] += $adjustment->amount;
                $seriesData[$id]['adjustments'][] = [
                    'date' => $date,
                    'amount' => $adjustment->amount,
                ];
            }

            // Apply transactions for this date
            if (isset($transactionsByDate[$date])) {
                foreach ($transactionsByDate[$date] as $transaction) {
                    $accountId = $transaction->account_id;

                    switch ($transaction->type->value) {
                        case 'income':
                        case 'debt_collection': // Money comes to regular account
                            if (isset($runningBalances[$accountId])) {
                                $runningBalances[$accountId] += (float) $transaction->amount;
                            }
                            break;
                        case 'expense':
                        case 'debt_payment': // Money goes from regular account
                            if (isset($runningBalances[$accountId])) {
                                $runningBalances[$accountId] -= (float) $transaction->amount;
                            }
                            break;
                        case 'transfer':
                            if (isset($runningBalances[$accountId])) {
                                $runningBalances[$accountId] -= (float) $transaction->amount;
                            }
                            if ($transaction->to_account_id && isset($runningBalances[$transaction->to_account_id])) {
                                $runningBalances[$transaction->to_account_id] += (float) $transaction->to_amount;
                            }
                            break;
                    }
                }
            }

            // Calculate balance for each account in base currency
            $totalInBase = 0;
            foreach ($accounts as $account) {
                $balance = $runningBalances[$account->id] ?? 0;
                $balanceInBase = $account->currency_id === $baseCurrency->id
                    ? $balance
                    : $account->currency->convertTo($balance, $baseCurrency);

                $seriesData[$account->id]['data'][] = round($balanceInBase, $decimals);
                $totalInBase += $balanceInBase;
            }

            $totalData[] = round($totalInBase, $decimals);
        }

        // Build series array
        $series = [];
        foreach ($accounts as $account) {
            $series[] = $seriesData[$account->id];
        }
        // Add total series
        $series[] = [
            'name' => 'Total',
            'type' => 'total',
            'data' => $totalData,
        ];

        return [
            'dates' => $dates,
            'series' => $series,
            'currency' => $baseCurrency->symbol,
            'decimals' => $decimals,
        ];
    }

    public function getSummary(?int $baseCurrencyId = null): array
    {
        $baseCurrency = $baseCurrencyId
            ? Currency::find($baseCurrencyId)
            : Currency::getBase();

        if (! $baseCurrency) {
            return [
                'total_balance' => 0,
                'debts_impact' => 0,
                'net_worth' => 0,
                'base_currency_id' => null,
                'accounts_count' => 0,
                'debts_count' => 0,
            ];
        }

        // Regular accounts (bank, crypto, cash)
        $regularAccounts = $this->getAll(onlyActive: true, excludeDebts: true);
        $totalRegularBalance = 0;

        foreach ($regularAccounts as $account) {
            $balance = $account->current_balance;

            if ($account->currency_id === $baseCurrency->id) {
                $totalRegularBalance += $balance;
            } else {
                $totalRegularBalance += $account->currency->convertTo($balance, $baseCurrency);
            }
        }

        // Debts
        $debts = Account::with('currency')
            ->where('type', 'debt')
            ->where('is_active', true)
            ->where('is_paid_off', false)
            ->get();

        $debtsImpact = 0;
        foreach ($debts as $debt) {
            $remainingDebt = $debt->current_balance;
            $remainingInBase = $debt->currency_id === $baseCurrency->id
                ? $remainingDebt
                : $debt->currency->convertTo($remainingDebt, $baseCurrency);

            // i_owe decreases capital, owed_to_me increases
            $debtsImpact += $debt->debt_type->capitalImpact() * $remainingInBase;
        }

        $netWorth = $totalRegularBalance + $debtsImpact;

        $decimals = $baseCurrency->decimals;

        return [
            'total_balance' => round($totalRegularBalance, $decimals),
            'debts_impact' => round($debtsImpact, $decimals),
            'net_worth' => round($netWorth, $decimals),
            'currency' => $baseCurrency->symbol,
            'currency_code' => $baseCurrency->code,
            'decimals' => $decimals,
            'accounts_count' => $regularAccounts->count(),
            'debts_count' => $debts->count(),
        ];
    }

    public function getBalanceComparison(): array
    {
        $baseCurrency = Currency::getBase();
        if (! $baseCurrency) {
            return [
                'current' => 0,
                'previous' => null,
                'currency' => '$',
                'decimals' => 2,
            ];
        }

        // Get current total balance
        $summary = $this->getSummary();
        $currentBalance = $summary['total_balance'];

        // Get balance at the end of the previous month
        $lastDayOfPrevMonth = AppTime::now()->subMonth()->endOfMonth()->format('Y-m-d');
        $firstDayOfPrevMonth = AppTime::now()->subMonth()->startOfMonth()->format('Y-m-d');

        $history = $this->getBalanceHistory($firstDayOfPrevMonth, $lastDayOfPrevMonth);

        // Find the Total series and get the last value
        $previousBalance = null;
        foreach ($history['series'] as $series) {
            if ($series['type'] === 'total' && ! empty($series['data'])) {
                $previousBalance = end($series['data']);
                break;
            }
        }

        return [
            'current' => $currentBalance,
            'previous' => $previousBalance,
            'currency' => $baseCurrency->symbol,
            'decimals' => $baseCurrency->decimals,
        ];
    }

    private function loadBalance(Account $account): Account
    {
        $account->setAttribute('current_balance', $account->current_balance);

        return $account;
    }
}

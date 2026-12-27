<?php

use App\DTOs\ReportFilterData;
use App\Enums\UserRole;
use App\Models\Account;
use App\Models\Currency;
use App\Models\Transaction;
use App\Repositories\AccountBalanceRepository;
use App\Services\AccountService;
use App\Services\Reports\NetWorthReportService;
use App\Support\AppTime;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actor = ssoUser();
    $this->currency = Currency::firstOrCreate(['code' => 'USD'], [
        'name' => 'US Dollar', 'symbol' => '$', 'decimals' => 2, 'is_base' => true, 'rate' => 1,
    ]);
    $this->account = Account::create([
        'name' => 'Card', 'type' => 'bank', 'currency_id' => $this->currency->id,
        'initial_balance' => 10000, 'is_active' => true,
    ]);
    $this->url = "/api/accounts/{$this->account->id}/adjustments";
});

it('records a fixed correction without creating a transaction or changing the opening balance', function () {
    callAs('POST', $this->url, [
        'balance' => 9500, 'expected_balance' => 10000, 'comment' => 'Bank statement',
    ], $this->actor)->assertCreated();

    expect($this->account->current_balance)->toBe(9500.0)
        ->and($this->account->fresh()->initial_balance)->toBe('10000.00')
        ->and(Transaction::count())->toBe(0);

    Transaction::create([
        'account_id' => $this->account->id, 'amount' => 500, 'type' => 'expense',
        'date' => AppTime::now()->subDay()->toDateString(),
    ]);

    callAs('GET', $this->url, [], $this->actor)->assertOk()
        ->assertJsonPath('balance', 9000)
        ->assertJsonPath('history.0.before', 10000)
        ->assertJsonPath('history.0.after', 9500)
        ->assertJsonPath('history.0.amount', -500)
        ->assertJsonPath('history.0.comment', 'Bank statement');

    expect($this->account->current_balance)->toBe(9000.0);
});

it('excludes future payments from reconciliation and rejects stale or redundant updates', function () {
    Transaction::create([
        'account_id' => $this->account->id, 'amount' => 1000, 'type' => 'expense',
        'date' => AppTime::now()->addDay()->toDateString(),
    ]);
    callAs('GET', $this->url, [], $this->actor)->assertJsonPath('balance', 10000);

    $input = ['expected_balance' => 10000, 'balance' => 10200.15];
    callAs('POST', $this->url, $input, $this->actor)->assertCreated();
    callAs('POST', $this->url, $input, $this->actor)->assertStatus(409);
    callAs('POST', $this->url, [
        'expected_balance' => 10200.15, 'balance' => 10200.15,
    ], $this->actor)->assertUnprocessable();
    expect($this->account->current_balance)->toBe(9200.15)
        ->and($this->account->adjustments()->count())->toBe(1);
});

it('applies each adjustment exactly once across chart boundaries and net worth', function () {
    $yesterday = AppTime::now()->subDay()->toDateString();
    $today = AppTime::today();
    $tomorrow = AppTime::now()->addDay()->toDateString();
    $other = Account::create([
        'name' => 'Wallet', 'type' => 'cash', 'currency_id' => $this->currency->id,
        'initial_balance' => 0, 'is_active' => true,
    ]);

    callAs('POST', $this->url, ['expected_balance' => 10000, 'balance' => 9900], $this->actor)->assertCreated();
    callAs('POST', $this->url, ['expected_balance' => 9900, 'balance' => 0], $this->actor)->assertCreated();
    callAs('POST', "/api/accounts/{$other->id}/adjustments", [
        'expected_balance' => 0, 'balance' => 25,
    ], $this->actor)->assertCreated();

    $service = app(AccountService::class);
    $history = $service->getBalanceHistory($yesterday, $tomorrow);
    $series = collect($history['series'])->keyBy('name');
    expect($series['Card']['data'])->toBe([10000.0, 0.0, 0.0])
        ->and($series['Card']['adjustments'])->toBe([
            ['date' => $today, 'amount' => -100.0],
            ['date' => $today, 'amount' => -9900.0],
        ])
        ->and($series['Wallet']['adjustments'])->toHaveCount(1)
        ->and($series['Total']['data'])->toBe([10000.0, 25.0, 25.0]);

    $next = $service->getBalanceHistory($tomorrow, $tomorrow);
    expect($next['series'][0]['adjustments'])->toBeEmpty()
        ->and(collect($next['series'])->last()['data'])->toBe([25.0]);

    $repo = app(AccountBalanceRepository::class);
    expect($repo->getBalanceAtDate($this->account, $yesterday))->toBe(10000.0)
        ->and($repo->getBalanceAtDate($this->account, $today))->toBe(0.0);
});

it('includes same-day transfers and later corrections in both account and reporting balances', function () {
    $today = AppTime::today();
    $wallet = Account::create([
        'name' => 'Cash', 'type' => 'cash', 'currency_id' => $this->currency->id,
        'initial_balance' => 0, 'is_active' => true,
    ]);
    Transaction::create([
        'type' => 'transfer', 'account_id' => $this->account->id, 'to_account_id' => $wallet->id,
        'amount' => 150, 'to_amount' => 150, 'date' => $today,
    ]);
    callAs('GET', $this->url, [], $this->actor)->assertJsonPath('balance', 9850);
    callAs('POST', $this->url, [
        'expected_balance' => 9850, 'balance' => '9500.25',
    ], $this->actor)->assertCreated();

    $filters = new ReportFilterData(periodType: 'custom', startDate: $today, endDate: $today);
    $netWorth = app(NetWorthReportService::class);
    $chart = app(AccountService::class)->getBalanceHistory($today, $today);
    expect($wallet->current_balance)->toBe(150.0)
        ->and(collect($chart['series'])->last()['data'])->toBe([9650.25])
        ->and($netWorth->getCurrent($filters)['current'])->toBe(9650.25)
        ->and($netWorth->getHistory($filters)['values'])->toBe([9650.25]);
});

it('preserves the smallest unit of an eight-decimal crypto wallet', function () {
    $this->currency->update(['decimals' => 8]);
    $this->account->update(['type' => 'crypto', 'initial_balance' => 0]);

    callAs('POST', $this->url, [
        'expected_balance' => 0, 'balance' => '0.00000001',
    ], $this->actor)->assertCreated();
    callAs('POST', $this->url, [
        'expected_balance' => 0.00000001, 'balance' => '0.00000003',
    ], $this->actor)->assertCreated();

    expect($this->account->current_balance)->toBe(0.00000003);
    callAs('GET', $this->url, [], $this->actor)->assertJsonPath('history.0.after', 0.00000003);
});

it('enforces access and input restrictions', function () {
    $viewer = ssoUser(UserRole::ReadOnly);
    $input = ['expected_balance' => 10000, 'balance' => 8000];
    callAs('GET', $this->url, [], $viewer)->assertOk();
    callAs('POST', $this->url, $input, $viewer)->assertForbidden();
    callAs('POST', $this->url, [
        'expected_balance' => 10000, 'balance' => '1.234', 'comment' => str_repeat('a', 501),
    ], $this->actor)->assertJsonValidationErrors(['balance', 'comment']);

    $this->account->update(['type' => 'debt', 'target_amount' => 500, 'debt_type' => 'i_owe']);
    callAs('POST', $this->url, $input, $this->actor)->assertNotFound();
    expect($this->account->adjustments()->count())->toBe(0);
});

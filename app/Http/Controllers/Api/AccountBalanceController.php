<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Models\Account;
use Illuminate\Http\JsonResponse;

class AccountBalanceController extends Controller
{
    /**
     * Get all accounts with their current balances
     */
    public function index(): JsonResponse
    {
        $accounts = Account::all();
        
        $accountsWithBalances = $accounts->map(function ($account) {
            $balance = $account->ledgerBalance();
            
            return [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'balance' => $balance,
                'balance_formatted' => $this->formatCurrency($balance),
            ];
        });
        
        return response()->json($accountsWithBalances);
    }
    
    /**
     * Get balance for a specific account
     */
    public function show(Account $account): JsonResponse
    {
        $balance = $account->ledgerBalance();
        
        return response()->json([
            'id' => $account->id,
            'code' => $account->code,
            'name' => $account->name,
            'type' => $account->type,
            'balance' => $balance,
            'balance_formatted' => $this->formatCurrency($balance),
        ]);
    }
    
    /**
     * Format currency in cents to Euro string
     */
    private function formatCurrency(int $cents): string
    {
        $euros = $cents / 100;
        return number_format($euros, 2, ',', '.') . ' €';
    }
}

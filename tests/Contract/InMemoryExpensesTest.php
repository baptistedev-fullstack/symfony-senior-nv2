<?php

namespace App\Tests\Contract;

use App\Application\Port\Expenses;
use App\Tests\Support\Memory\InMemoryExpenses;
use PHPUnit\Framework\TestCase;

final class InMemoryExpensesTest extends TestCase
{
    use ExpensesContract;

    private function expenses(): Expenses
    {
        return new InMemoryExpenses();
    }
}

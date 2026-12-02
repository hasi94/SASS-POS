<?php

declare(strict_types=1);

namespace Flexipos\Finance\Registry;

use Flexipos\Finance\Features\ApproveExpense\ApproveExpenseHandler;
use Flexipos\Finance\Features\CancelExpense\CancelExpenseHandler;
use Flexipos\Finance\Features\CloseFiscalYear\CloseFiscalYearHandler;
use Flexipos\Finance\Features\CreateAccount\CreateAccountHandler;
use Flexipos\Finance\Features\CreateExpenseCategory\CreateExpenseCategoryHandler;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccountHandler;
use Flexipos\Finance\Features\CreateFiscalYear\CreateFiscalYearHandler;
use Flexipos\Finance\Features\DeactivateAccount\DeactivateAccountHandler;
use Flexipos\Finance\Features\DeactivateExpenseCategory\DeactivateExpenseCategoryHandler;
use Flexipos\Finance\Features\DeactivateFinancialAccount\DeactivateFinancialAccountHandler;
use Flexipos\Finance\Features\DeleteAccount\DeleteAccountHandler;
use Flexipos\Finance\Features\DeleteExpenseCategory\DeleteExpenseCategoryHandler;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccountHandler;
use Flexipos\Finance\Features\DeleteFiscalYear\DeleteFiscalYearHandler;
use Flexipos\Finance\Features\PayExpense\PayExpenseHandler;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransactionHandler;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReactivateAccount\ReactivateAccountHandler;
use Flexipos\Finance\Features\ReactivateExpenseCategory\ReactivateExpenseCategoryHandler;
use Flexipos\Finance\Features\ReactivateFinancialAccount\ReactivateFinancialAccountHandler;
use Flexipos\Finance\Features\RecordExpense\RecordExpenseHandler;
use Flexipos\Finance\Features\RejectExpense\RejectExpenseHandler;
use Flexipos\Finance\Features\RenameFiscalPeriod\RenameFiscalPeriodHandler;
use Flexipos\Finance\Features\RenameFiscalYear\RenameFiscalYearHandler;
use Flexipos\Finance\Features\ReopenFiscalYear\ReopenFiscalYearHandler;
use Flexipos\Finance\Features\ReparentAccount\ReparentAccountHandler;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransactionHandler;
use Flexipos\Finance\Features\ReverseExpensePayment\ReverseExpensePaymentHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Features\TransitionFiscalPeriod\TransitionFiscalPeriodHandler;
use Flexipos\Finance\Features\UpdateAccount\UpdateAccountHandler;
use Flexipos\Finance\Features\UpdateExpenseCategory\UpdateExpenseCategoryHandler;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccountHandler;
use Flexipos\Finance\Journal\DatabasePostingService;

/**
 * The audit actions this package's handlers write through
 * `AuditTrail::record()` (T-032 plan Ruling 11, AC-65, T-017 Ruling 3).
 *
 * **Built from each handler's own `ACTION` constant, so no literal is
 * copied** (the organization, catalog and customers precedent): this list
 * cannot drift from what the handlers actually pass. The plan's fifteen
 * actions are all here as of chunk D.
 */
final class FinanceAuditActions
{
    /**
     * The module every action below belongs to.
     */
    public const MODULE = 'finance';

    /**
     * @var list<string>
     */
    public const ALL = [
        CreateAccountHandler::ACTION,
        UpdateAccountHandler::ACTION,
        ReparentAccountHandler::ACTION,
        DeactivateAccountHandler::ACTION,
        ReactivateAccountHandler::ACTION,
        DeleteAccountHandler::ACTION,
        CreateFiscalYearHandler::ACTION,
        RenameFiscalYearHandler::ACTION,
        DeleteFiscalYearHandler::ACTION,
        RenameFiscalPeriodHandler::ACTION,
        TransitionFiscalPeriodHandler::ACTION_SOFT_CLOSED,
        TransitionFiscalPeriodHandler::ACTION_CLOSED,
        TransitionFiscalPeriodHandler::ACTION_REOPENED,
        CloseFiscalYearHandler::ACTION,
        ReopenFiscalYearHandler::ACTION,
        DatabasePostingService::ACTION_POSTED,
        DatabasePostingService::ACTION_REVERSED,
        // T-042 (Ruling 11): the seven cash and bank actions.
        CreateFinancialAccountHandler::ACTION,
        UpdateFinancialAccountHandler::ACTION,
        DeactivateFinancialAccountHandler::ACTION,
        ReactivateFinancialAccountHandler::ACTION,
        DeleteFinancialAccountHandler::ACTION,
        PostTransferHandler::ACTION,
        ReverseTransferHandler::ACTION,
        // T-043 (Ruling 11): the two bank transaction actions.
        PostBankTransactionHandler::ACTION,
        ReverseBankTransactionHandler::ACTION,
        // T-046 (Ruling 15): the eleven expense actions, each added in the step that creates its handler.
        CreateExpenseCategoryHandler::ACTION,
        UpdateExpenseCategoryHandler::ACTION,
        DeactivateExpenseCategoryHandler::ACTION,
        ReactivateExpenseCategoryHandler::ACTION,
        DeleteExpenseCategoryHandler::ACTION,
        RecordExpenseHandler::ACTION,
        ApproveExpenseHandler::ACTION,
        RejectExpenseHandler::ACTION,
        CancelExpenseHandler::ACTION,
        PayExpenseHandler::ACTION,
        ReverseExpensePaymentHandler::ACTION,
    ];

    private function __construct() {}
}

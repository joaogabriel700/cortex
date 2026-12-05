<?php

use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Finance\PlanController;
use App\Http\Controllers\Auth\ProfileController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\Career\AchievementController;
use App\Http\Controllers\Career\ApplicationController;
use App\Http\Controllers\Finance\AccountController;
use App\Http\Controllers\Finance\BudgetController;
use App\Http\Controllers\Finance\CardController;
use App\Http\Controllers\Finance\CardInvoiceController;
use App\Http\Controllers\Finance\CardPurchaseController;
use App\Http\Controllers\Finance\CategoryController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\Finance\GoalController;
use App\Http\Controllers\Finance\SimulationController;
use App\Http\Controllers\Finance\IdentityController;
use App\Http\Controllers\Finance\ImportController;
use App\Http\Controllers\Finance\InvestmentController;
use App\Http\Controllers\Finance\OccurrenceController;
use App\Http\Controllers\Finance\RecurrenceController;
use App\Http\Controllers\Finance\TodayController;
use App\Http\Controllers\Finance\TransactionController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Ideas\IdeaController;
use App\Http\Controllers\Internal\TickController;
use App\Http\Controllers\Studies\ConceptController;
use App\Http\Controllers\Studies\CourseController;
use App\Http\Controllers\Tasks\TaskController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->middleware('throttle:60,1')->name('health');

Route::post('/internal/tick', TickController::class)->middleware('throttle:10,1')->name('internal.tick');

Route::prefix('v1/auth')->name('auth.')->group(function (): void {
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:login')->name('login');

    // No tenant transaction: signing out only touches the session.
    Route::post('/logout', [SessionController::class, 'destroy'])
        ->middleware(['auth:sanctum', 'session.mark', 'throttle:authenticated'])->name('logout');

    Route::get('/session', [SessionController::class, 'show'])
        ->middleware(['authenticated', 'throttle:authenticated'])->name('session');
});

// POST and PUT are the online writes of the first delivery, until the sync exists.
// Accounts and categories have no DELETE: they are archived (archived_at).
Route::prefix('v1')->middleware(['authenticated', 'throttle:authenticated'])->group(function (): void {
    Route::patch('/account/profile', [ProfileController::class, 'update'])->name('account.profile');

    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
    Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
    Route::get('/accounts/{id}', [AccountController::class, 'show'])->whereUuid('id')->name('accounts.show');
    Route::put('/accounts/{id}', [AccountController::class, 'update'])->whereUuid('id')->name('accounts.update');

    Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
    Route::put('/categories/{id}', [CategoryController::class, 'update'])->whereUuid('id')->name('categories.update');

    Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
    Route::post('/transactions', [TransactionController::class, 'store'])->name('transactions.store');
    Route::get('/transactions/{id}', [TransactionController::class, 'show'])->whereUuid('id')->name('transactions.show');
    Route::put('/transactions/{id}', [TransactionController::class, 'update'])->whereUuid('id')->name('transactions.update');
    Route::delete('/transactions/{id}', [TransactionController::class, 'destroy'])->whereUuid('id')->name('transactions.destroy');

    Route::get('/recurrences', [RecurrenceController::class, 'index'])->name('recurrences.index');
    Route::post('/recurrences', [RecurrenceController::class, 'store'])->name('recurrences.store');
    Route::get('/recurrences/{id}', [RecurrenceController::class, 'show'])->whereUuid('id')->name('recurrences.show');
    Route::put('/recurrences/{id}', [RecurrenceController::class, 'update'])->whereUuid('id')->name('recurrences.update');

    Route::get('/recurrence-occurrences', [OccurrenceController::class, 'index'])->name('occurrences.index');
    Route::post('/recurrence-occurrences/{id}/confirm', [OccurrenceController::class, 'confirm'])
        ->whereUuid('id')->name('occurrences.confirm');

    Route::get('/cards', [CardController::class, 'index'])->name('cards.index');
    Route::post('/cards', [CardController::class, 'store'])->name('cards.store');
    Route::get('/cards/{id}', [CardController::class, 'show'])->whereUuid('id')->name('cards.show');
    Route::put('/cards/{id}', [CardController::class, 'update'])->whereUuid('id')->name('cards.update');
    Route::delete('/cards/{id}', [CardController::class, 'destroy'])->whereUuid('id')->name('cards.destroy');
    Route::get('/cards/{id}/invoices', [CardController::class, 'invoices'])->whereUuid('id')->name('cards.invoices');
    Route::get('/card-invoices/{id}', [CardInvoiceController::class, 'show'])->whereUuid('id')->name('invoices.show');
    Route::put('/card-invoices/{id}', [CardInvoiceController::class, 'update'])->whereUuid('id')->name('invoices.update');

    Route::post('/card-purchases', [CardPurchaseController::class, 'store'])->name('purchases.store');
    Route::get('/card-purchases/{id}', [CardPurchaseController::class, 'show'])->whereUuid('id')->name('purchases.show');
    Route::put('/card-purchases/{id}', [CardPurchaseController::class, 'update'])->whereUuid('id')->name('purchases.update');
    Route::delete('/card-purchases/{id}', [CardPurchaseController::class, 'destroy'])->whereUuid('id')->name('purchases.destroy');

    Route::get('/budgets', [BudgetController::class, 'index'])->name('budgets.index');
    Route::post('/budgets/copy', [BudgetController::class, 'copy'])->name('budgets.copy');
    Route::put('/budgets/{id}', [BudgetController::class, 'upsert'])->whereUuid('id')->name('budgets.upsert');
    Route::delete('/budgets/{id}', [BudgetController::class, 'destroy'])->whereUuid('id')->name('budgets.destroy');
    Route::get('/finance/months/{month}', [BudgetController::class, 'month'])->name('finance.month');

    Route::get('/today', TodayController::class)->name('today');
    Route::put('/recurrence-occurrences/{id}', [OccurrenceController::class, 'update'])->whereUuid('id')->name('occurrences.update');
    Route::delete('/recurrences/{id}', [RecurrenceController::class, 'destroy'])->whereUuid('id')->name('recurrences.destroy');

    Route::get('/investment-products', [InvestmentController::class, 'index'])->name('investments.index');
    Route::post('/investment-products', [InvestmentController::class, 'store'])->name('investments.store');
    Route::get('/investment-products/{id}', [InvestmentController::class, 'show'])->whereUuid('id')->name('investments.show');
    Route::put('/investment-products/{id}', [InvestmentController::class, 'update'])->whereUuid('id')->name('investments.update');
    Route::put('/investment-rates/{id}', [IdentityController::class, 'putRate'])->whereUuid('id')->name('rates.put');
    Route::delete('/investment-rates/{id}', [IdentityController::class, 'deleteRate'])->whereUuid('id')->name('rates.destroy');
    Route::put('/investment-balance-checks/{id}', [IdentityController::class, 'putCheck'])->whereUuid('id')->name('checks.put');
    Route::delete('/investment-balance-checks/{id}', [IdentityController::class, 'deleteCheck'])->whereUuid('id')->name('checks.destroy');

    Route::get('/goals', [GoalController::class, 'index'])->name('goals.index');
    Route::post('/goals', [GoalController::class, 'store'])->name('goals.store');
    Route::put('/goals/{id}', [GoalController::class, 'update'])->whereUuid('id')->name('goals.update');
    Route::delete('/goals/{id}', [GoalController::class, 'destroy'])->whereUuid('id')->name('goals.destroy');

    Route::get('/imports', [ImportController::class, 'index'])->name('imports.index');
    Route::post('/imports/sheet/inspect', [ImportController::class, 'inspectSheet'])->name('imports.sheet.inspect');
    Route::post('/imports/sheet', [ImportController::class, 'storeSheet'])->name('imports.sheet.store');
    Route::post('/imports/inspect', [ImportController::class, 'inspect'])->name('imports.inspect');
    Route::post('/imports', [ImportController::class, 'store'])->name('imports.store');
    Route::delete('/imports/{id}', [ImportController::class, 'destroy'])->whereUuid('id')->name('imports.destroy');

    Route::get('/tasks/calendar', [TaskController::class, 'calendar'])->name('tasks.calendar');
    Route::get('/tasks/day', [TaskController::class, 'day'])->name('tasks.day');
    Route::get('/tasks/routines', [TaskController::class, 'routines'])->name('tasks.routines');
    Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
    Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store');
    Route::put('/tasks/{id}', [TaskController::class, 'update'])->whereUuid('id')->name('tasks.update');
    Route::put('/tasks/{id}/done', [TaskController::class, 'done'])->whereUuid('id')->name('tasks.done');
    Route::delete('/tasks/{id}', [TaskController::class, 'destroy'])->whereUuid('id')->name('tasks.destroy');

    Route::get('/courses', [CourseController::class, 'index'])->name('courses.index');
    Route::post('/courses', [CourseController::class, 'store'])->name('courses.store');
    Route::put('/courses/{id}', [CourseController::class, 'update'])->whereUuid('id')->name('courses.update');
    Route::delete('/courses/{id}', [CourseController::class, 'destroy'])->whereUuid('id')->name('courses.destroy');
    Route::post('/courses/{id}/plan', [CourseController::class, 'plan'])->whereUuid('id')->name('courses.plan');
    Route::get('/concepts', [ConceptController::class, 'index'])->name('concepts.index');
    Route::post('/concepts', [ConceptController::class, 'store'])->name('concepts.store');
    Route::put('/concepts/{id}', [ConceptController::class, 'update'])->whereUuid('id')->name('concepts.update');
    Route::post('/concepts/{id}/review', [ConceptController::class, 'review'])->whereUuid('id')->name('concepts.review');
    Route::delete('/concepts/{id}', [ConceptController::class, 'destroy'])->whereUuid('id')->name('concepts.destroy');

    Route::get('/job-applications', [ApplicationController::class, 'index'])->name('applications.index');
    Route::post('/job-applications', [ApplicationController::class, 'store'])->name('applications.store');
    Route::put('/job-applications/{id}', [ApplicationController::class, 'update'])->whereUuid('id')->name('applications.update');
    Route::delete('/job-applications/{id}', [ApplicationController::class, 'destroy'])->whereUuid('id')->name('applications.destroy');
    Route::get('/achievements', [AchievementController::class, 'index'])->name('achievements.index');
    Route::post('/achievements', [AchievementController::class, 'store'])->name('achievements.store');
    Route::put('/achievements/{id}', [AchievementController::class, 'update'])->whereUuid('id')->name('achievements.update');
    Route::delete('/achievements/{id}', [AchievementController::class, 'destroy'])->whereUuid('id')->name('achievements.destroy');
    Route::get('/ideas', [IdeaController::class, 'index'])->name('ideas.index');
    Route::post('/ideas', [IdeaController::class, 'store'])->name('ideas.store');
    Route::put('/ideas/{id}', [IdeaController::class, 'update'])->whereUuid('id')->name('ideas.update');
    Route::delete('/ideas/{id}', [IdeaController::class, 'destroy'])->whereUuid('id')->name('ideas.destroy');
    Route::post('/ideas/{id}/convert', [IdeaController::class, 'convert'])->whereUuid('id')->name('ideas.convert');
    Route::post('/account/password', [PasswordController::class, 'update'])->name('account.password');
    Route::get('/backup/export', [BackupController::class, 'export'])->middleware('throttle:6,1')->name('backup.export');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::patch('/notification-preferences', [NotificationController::class, 'update'])->name('notifications.preferences');
    Route::post('/card-purchases/{id}/anticipate', [CardPurchaseController::class, 'anticipate'])->whereUuid('id')->name('purchases.anticipate');
    Route::get('/monthly-plans/{month}', [PlanController::class, 'show'])->name('plans.show');
    Route::put('/monthly-plans/{month}', [PlanController::class, 'put'])->name('plans.put');
    Route::post('/monthly-plan-items', [PlanController::class, 'store'])->name('plan-items.store');
    Route::put('/monthly-plan-items/{id}', [PlanController::class, 'update'])->whereUuid('id')->name('plan-items.update');
    Route::delete('/monthly-plan-items/{id}', [PlanController::class, 'destroy'])->whereUuid('id')->name('plan-items.destroy');
    Route::get('/monthly-plan-items/{id}/candidates', [PlanController::class, 'candidates'])->whereUuid('id')->name('plan-items.candidates');
    Route::put('/monthly-plan-items/{id}/fulfilment', [PlanController::class, 'link'])->whereUuid('id')->name('plan-items.link');
    Route::delete('/monthly-plan-items/{id}/fulfilment', [PlanController::class, 'unlink'])->whereUuid('id')->name('plan-items.unlink');
    Route::post('/simulations/compound', [SimulationController::class, 'compound'])->name('simulations.compound');
    Route::get('/goals/{id}/projection', [SimulationController::class, 'goal'])->whereUuid('id')->name('goals.projection');
    Route::get('/attachments', [AttachmentController::class, 'index'])->name('attachments.index');
    Route::post('/attachments', [AttachmentController::class, 'store'])->name('attachments.store');
    Route::get('/attachments/{id}/file', [AttachmentController::class, 'download'])->whereUuid('id')->name('attachments.download');
    Route::delete('/attachments/{id}', [AttachmentController::class, 'destroy'])->whereUuid('id')->name('attachments.destroy');
});

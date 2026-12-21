<?php

namespace App\Modules\Demo;

use App\Modules\Career\AchievementWriter;
use App\Modules\Career\ApplicationWriter;
use App\Modules\Finance\Accounts\AccountWriter;
use App\Modules\Finance\Cards\CardPurchaseWriter;
use App\Modules\Finance\Cards\CardWriter;
use App\Modules\Finance\Cards\Invoices;
use App\Modules\Finance\Categories\CategoryWriter;
use App\Modules\Finance\Goals\GoalWriter;
use App\Modules\Finance\Investments\BalanceCheckWriter;
use App\Modules\Finance\Investments\ProductWriter;
use App\Modules\Finance\Investments\RateWriter;
use App\Modules\Finance\Ledger\TransactionWriter;
use App\Modules\Finance\Planning\BudgetWriter;
use App\Modules\Finance\Planning\MonthlyPlanWriter;
use App\Modules\Finance\Planning\PlanItemWriter;
use App\Modules\Finance\Recurrences\OccurrenceGenerator;
use App\Modules\Finance\Recurrences\Occurrences;
use App\Modules\Finance\Recurrences\RecurrenceWriter;
use App\Modules\Finance\Support\IdentityWriter;
use App\Modules\Ideas\IdeaWriter;
use App\Modules\Studies\ConceptWriter;
use App\Modules\Studies\CoursePlanner;
use App\Modules\Studies\CourseWriter;
use App\Modules\Tasks\TaskWriter;
use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Finance\DefaultCategories;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Fictional data for one user, relative to today, written only through the writers of the app.
 * Every record has an id made from its own name, and one that already exists is skipped (also a
 * deleted one), so running it again adds nothing and never brings back what the person removed.
 * Run it inside the tenant transaction of the user.
 */
class DemoData
{
    private string $user = '';

    private CarbonImmutable $today;

    private int $made = 0;

    /** @return int records created now */
    public function fill(string $userId): int
    {
        $this->user = $userId;
        $this->made = 0;
        $this->today = CarbonImmutable::parse(OccurrenceGenerator::today($userId), 'UTC');

        $this->accounts();
        $this->categories();
        $this->investments();
        $this->study();
        $this->tasks();
        $this->goals();
        $this->ledger();
        $this->cards();
        $this->recurrences();
        $this->planning();
        $this->career();
        $this->ideas();

        return $this->made;
    }

    // ---- Helpers ----------------------------------------------------------------------------

    /** The same name always gives the same id, shaped as the UUIDv7 the writers take. */
    private function id(string $key): string
    {
        $hex = hash('sha256', "demo-seed|{$this->user}|{$key}");
        $hex = substr($hex, 0, 12).'7'.substr($hex, 13, 3).dechex(8 + hexdec($hex[16]) % 4).substr($hex, 17, 15);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    /** Runs $make with the id of $key unless that record is already there. */
    private function add(string $table, string $key, Closure $make): string
    {
        return $this->addWithId($table, $this->id($key), $make);
    }

    private function addWithId(string $table, string $id, Closure $make): string
    {
        if (! DB::table($table)->where('user_id', $this->user)->where('id', $id)->exists()) {
            $make($id);
            $this->made++;
        }

        return $id;
    }

    /** A day counted from today. */
    private function day(int $offset): string
    {
        return $this->today->addDays($offset)->toDateString();
    }

    /** A day of the month, counting months from this one (0), clamped to the month length. */
    private function on(int $month, int $dayOfMonth): string
    {
        $first = $this->today->startOfMonth()->addMonthsNoOverflow($month);

        return $first->day(min($dayOfMonth, $first->daysInMonth))->toDateString();
    }

    private function first(int $month): string
    {
        return $this->today->startOfMonth()->addMonthsNoOverflow($month)->toDateString();
    }

    private function past(string $date): bool
    {
        return $date <= $this->today->toDateString();
    }

    private function category(string $systemKey): string
    {
        return DefaultCategories::idFor($this->user, $systemKey);
    }

    // ---- Finance ----------------------------------------------------------------------------

    private function accounts(): void
    {
        $writer = app(AccountWriter::class);
        $open = $this->on(-4, 1);

        foreach ([
            ['main', 'Conta Corrente Aurora', 'checking', 'Banco Aurora', 320000, 0],
            ['savings', 'Poupança Reserva', 'savings', 'Banco Aurora', 1200000, 1],
            ['cash', 'Carteira', 'cash', null, 15000, 2],
        ] as [$key, $name, $type, $institution, $balance, $order]) {
            $this->add('accounts', "account:{$key}", fn (string $id) => $writer->create($this->user, [
                'id' => $id, 'name' => $name, 'type' => $type, 'institution' => $institution, 'currency' => 'BRL',
                'opening_balance_cents' => $balance, 'opening_date' => $open, 'include_in_total' => true,
                'sort_order' => $order, 'archived_at' => null,
            ]));
        }
    }

    private function categories(): void
    {
        $writer = app(CategoryWriter::class);

        foreach ([
            ['market', 'expense', 'Mercado', 'expense.food', '#2FB67C', 20],
            ['pets', 'expense', 'Pets', null, '#E5A33D', 21],
            ['gym', 'expense', 'Academia', 'expense.health', '#7C5CFF', 22],
        ] as [$key, $kind, $name, $parent, $color, $order]) {
            $this->add('categories', "category:{$key}", fn (string $id) => $writer->create($this->user, [
                'id' => $id, 'parent_id' => $parent === null ? null : $this->category($parent), 'kind' => $kind, 'name' => $name,
                'icon' => null, 'color' => $color, 'sort_order' => $order, 'archived_at' => null,
            ]));
        }
    }

    private function investments(): void
    {
        $products = app(ProductWriter::class);
        $rates = app(RateWriter::class);
        $checks = app(BalanceCheckWriter::class);

        foreach ([
            ['treasury', 'Tesouro Selic 2029', 'treasury', 800000, 2000000, 0.1075],
            ['cdb', 'CDB Aurora 110% CDI', 'fixed_income', 500000, null, 0.118],
            ['fii', 'Fundo Imobiliário XPTO11', 'fund', 300000, 500000, 0.09],
        ] as [$key, $name, $type, $opening, $goal, $rate]) {
            $product = $this->add('investment_products', "product:{$key}", fn (string $id) => $products->create($this->user, [
                'id' => $id, 'name' => $name, 'institution' => 'Corretora Horizonte', 'type' => $type, 'currency' => 'BRL',
                'opening_balance_cents' => $opening, 'opening_date' => $this->on(-4, 1), 'goal_amount_cents' => $goal,
                'goal_target_date' => $goal === null ? null : $this->day(300), 'archived_at' => null,
            ]));

            $from = $this->on(-4, 1);
            $this->addWithId('investment_rates', IdentityWriter::uuid5("rate|{$product}|{$from}"), fn (string $id) => $rates->put($this->user, $id, null, true, [
                'product_id' => $product, 'effective_from' => $from, 'annual_rate' => number_format($rate, 4, '.', ''),
            ]));
        }

        // The real balance of the CDB, read from the app of the bank last month.
        $cdb = $this->id('product:cdb');
        $on = $this->on(-1, 28);
        $this->addWithId('investment_balance_checks', IdentityWriter::uuid5("check|{$cdb}|{$on}"), fn (string $id) => $checks->put($this->user, $id, null, true, [
            'product_id' => $cdb, 'checked_on' => $on, 'balance_cents' => 705000, 'note' => 'Saldo conferido no app da corretora',
        ]));
    }

    private function ledger(): void
    {
        $tx = app(TransactionWriter::class);
        $main = $this->id('account:main');
        $savings = $this->id('account:savings');
        $cash = $this->id('account:cash');

        $entry = fn (string $key, string $date, string $kind, int $cents, string $description, array $extra = []) => $this->past($date)
            ? $this->add('transactions', "tx:{$key}", fn (string $id) => $tx->create($this->user, $extra + [
                'id' => $id, 'kind' => $kind, 'occurred_on' => $date, 'amount_cents' => $cents, 'description' => $description,
                'notes' => null, 'account_id' => $main, 'counter_account_id' => null, 'counter_amount_cents' => null,
                'category_id' => null, 'card_invoice_id' => null, 'investment_product_id' => null,
                'recurrence_occurrence_id' => null, 'plan_item_id' => null,
            ]))
            : null;

        foreach ([-3, -2, -1, 0] as $month) {
            $i = $month + 3;

            // What a recurrence makes is created by it this month (see recurrences()).
            if ($month < 0) {
                foreach ([
                    ['salary', 5, 'income', 850000, 'Salário — Aurora Tech', 'income.salary'],
                    ['rent', 6, 'expense', 210000, 'Aluguel', 'expense.housing'],
                    ['internet', 12, 'expense', 11990, 'Internet fibra', 'expense.housing'],
                    ['plan', 10, 'expense', 38990, 'Plano de saúde', 'expense.health'],
                    ['stream', 15, 'expense', 3990, 'Streaming Prisma+', 'expense.subscriptions'],
                ] as [$key, $dom, $kind, $cents, $text, $category]) {
                    $entry("{$month}:{$key}", $this->on($month, $dom), $kind, $cents, $text, ['category_id' => $this->category($category)]);
                }

                $entry("{$month}:gym", $this->on($month, 3), 'expense', 11900, 'Academia', ['category_id' => $this->id('category:gym')]);
            }

            foreach ([8, 16, 24] as $n => $dom) {
                $entry("{$month}:market{$n}", $this->on($month, $dom), 'expense', 24000 + $i * 1370 + $n * 5330, 'Supermercado Bom Preço', ['category_id' => $this->id('category:market')]);
            }

            $entry("{$month}:fuel", $this->on($month, 9), 'expense', 18000 + $i * 400, 'Combustível', ['category_id' => $this->category('expense.transport')]);
            $entry("{$month}:ride", $this->on($month, 20), 'expense', 3490 + $i * 210, 'Corrida de aplicativo', ['category_id' => $this->category('expense.transport')]);
            $entry("{$month}:dinner", $this->on($month, 13), 'expense', 14500 + $i * 900, 'Restaurante Vila Nova', ['category_id' => $this->category('expense.leisure')]);
            $entry("{$month}:movie", $this->on($month, 27), 'expense', 6400, 'Cinema e pipoca', ['category_id' => $this->category('expense.leisure')]);
            $entry("{$month}:pet", $this->on($month, 18), 'expense', 15900 + $i * 300, 'Ração e petshop', ['category_id' => $this->id('category:pets')]);
            $entry("{$month}:market-cash", $this->on($month, 11), 'expense', 6200, 'Feira do bairro', ['account_id' => $cash, 'category_id' => $this->category('expense.food')]);
            $entry("{$month}:save", $this->on($month, 7), 'transfer', 100000, 'Reserva do mês', ['counter_account_id' => $savings]);

            foreach ([8 => ['treasury', 60000], 9 => ['cdb', 40000]] as $dom => [$product, $cents]) {
                $entry("{$month}:in-{$product}", $this->on($month, $dom), 'investment_in', $cents, 'Aporte mensal', ['investment_product_id' => $this->id("product:{$product}")]);
            }

            $entry("{$month}:in-fii", $this->on($month, 10), 'investment_in', 25000, 'Aporte em cotas', ['account_id' => null, 'investment_product_id' => $this->id('product:fii')]);
        }

        $entry('freelance:-2', $this->on(-2, 20), 'income', 120000, 'Projeto freelance — site institucional', ['category_id' => $this->category('income.freelance')]);
        $entry('freelance:-1', $this->on(-1, 19), 'income', 180000, 'Projeto freelance — loja virtual', ['category_id' => $this->category('income.freelance')]);
        $entry('freelance:0', $this->on(0, 2), 'income', 90000, 'Freelance — manutenção mensal', ['category_id' => $this->category('income.freelance')]);
        $entry('refund:-1', $this->on(-1, 22), 'income', 12990, 'Estorno de compra', ['category_id' => $this->category('income.refunds')]);
        $entry('redeem:-1', $this->on(-1, 15), 'investment_out', 30000, 'Resgate parcial', ['investment_product_id' => $this->id('product:cdb')]);
    }

    private function cards(): void
    {
        $cards = app(CardWriter::class);
        $purchases = app(CardPurchaseWriter::class);
        $tx = app(TransactionWriter::class);

        foreach ([
            ['gold', 'Cartão Aurora Platinum', '4821', 20, 28, 1500000],
            ['prisma', 'Cartão Loja Prisma', '7733', 8, 15, 400000],
        ] as [$key, $name, $last, $closing, $due, $limit]) {
            $this->add('credit_cards', "card:{$key}", fn (string $id) => $cards->create($this->user, [
                'id' => $id, 'name' => $name, 'institution' => 'Banco Aurora', 'last_four' => $last, 'currency' => 'BRL',
                'closing_day' => $closing, 'due_day' => $due, 'credit_limit_cents' => $limit,
                'default_payment_account_id' => $this->id('account:main'), 'archived_at' => null,
            ]));
        }

        $buy = fn (string $card, string $key, string $date, string $text, int $total, int $times, string $category) => $this->past($date)
            ? $this->add('card_purchases', "purchase:{$card}:{$key}", fn (string $id) => $purchases->create($this->user, [
                'id' => $id, 'card_id' => $this->id("card:{$card}"), 'category_id' => $this->category($category), 'kind' => 'purchase',
                'description' => $text, 'purchased_on' => $date, 'total_cents' => $total, 'installment_count' => $times,
                'first_installment_number' => 1, 'recurrence_occurrence_id' => null, 'plan_item_id' => null,
            ]))
            : null;

        $buy('gold', 'phone', $this->on(-3, 12), 'Smartphone Galaxy Aurora', 240000, 6, 'expense.shopping');
        $buy('gold', 'notebook', $this->on(-2, 6), 'Notebook de trabalho', 480000, 10, 'expense.shopping');
        $buy('gold', 'course', $this->on(-2, 14), 'Curso online — Laravel Avançado', 59700, 3, 'expense.education');
        $buy('gold', 'flight', $this->on(-1, 9), 'Passagem aérea para Lisboa', 89000, 2, 'expense.leisure');
        $buy('prisma', 'chair', $this->on(-2, 20), 'Cadeira ergonômica', 129900, 5, 'expense.shopping');
        $buy('prisma', 'sneakers', $this->on(-1, 5), 'Tênis esportivo', 45900, 3, 'expense.shopping');
        $buy('prisma', 'gift', $this->on(-1, 18), 'Presente de aniversário', 18000, 1, 'expense.shopping');

        foreach ([-3, -2, -1, 0] as $month) {
            $i = $month + 3;
            $buy('gold', "market:{$month}", $this->on($month, 14), 'Supermercado Premium', 41200 + $i * 1800, 1, 'expense.food');
            $buy('gold', "fuel:{$month}", $this->on($month, 19), 'Posto de combustível', 23000 + $i * 500, 1, 'expense.transport');
            $buy('gold', "pharmacy:{$month}", $this->on($month, 22), 'Farmácia', 18750 + $i * 900, 1, 'expense.health');
            $buy('prisma', "delivery:{$month}", $this->on($month, 3), 'Delivery de comida', 9800 + $i * 650, 1, 'expense.food');
        }

        // Invoices that are due long ago were paid from the main account; the latest ones stay open.
        foreach (app(Invoices::class)->cards($this->user, $this->today->toDateString(), false) as $entry) {
            foreach ($entry['invoices'] as $invoice) {
                if ($invoice['due_date'] <= $this->day(-5) && $invoice['items_cents'] > 0) {
                    $this->add('transactions', "pay:{$invoice['card_id']}:{$invoice['reference_month']}", fn (string $id) => $tx->create($this->user, [
                        'id' => $id, 'kind' => 'card_payment', 'occurred_on' => $invoice['due_date'], 'amount_cents' => $invoice['items_cents'],
                        'description' => 'Pagamento da fatura', 'notes' => null, 'account_id' => $this->id('account:main'),
                        'counter_account_id' => null, 'counter_amount_cents' => null, 'category_id' => null,
                        'card_invoice_id' => $invoice['id'], 'investment_product_id' => null,
                        'recurrence_occurrence_id' => null, 'plan_item_id' => null,
                    ]));
                }
            }
        }
    }

    private function recurrences(): void
    {
        $writer = app(RecurrenceWriter::class);
        $main = $this->id('account:main');

        $make = fn (string $key, string $kind, string $text, int $cents, int $dom, string $category) => $this->add('recurrences', "recurrence:{$key}", fn (string $id) => $writer->create($this->user, [
            'id' => $id, 'kind' => $kind, 'description' => $text, 'amount_cents' => $cents, 'frequency' => 'monthly', 'interval_count' => 1,
            'day_of_month' => $dom, 'start_date' => $this->on(-3, $dom), 'end_date' => null, 'account_id' => $main,
            'counter_account_id' => null, 'category_id' => str_contains($category, '-') ? $category : $this->category($category),
            'card_id' => null, 'investment_product_id' => null,
        ]));

        $salary = $make('salary', 'income', 'Salário — Aurora Tech', 850000, 5, 'income.salary');
        $rent = $make('rent', 'expense', 'Aluguel', 210000, 6, 'expense.housing');
        $make('internet', 'expense', 'Internet fibra', 11990, 12, 'expense.housing');
        $make('plan', 'expense', 'Plano de saúde', 38990, 10, 'expense.health');
        $make('stream', 'expense', 'Streaming Prisma+', 3990, 15, 'expense.subscriptions');
        $gym = $make('gym', 'expense', 'Academia', 11900, 3, $this->id('category:gym'));

        $this->add('recurrences', 'recurrence:cloud', fn (string $id) => $writer->create($this->user, [
            'id' => $id, 'kind' => 'expense', 'description' => 'Assinatura de armazenamento', 'amount_cents' => 2990, 'frequency' => 'monthly',
            'interval_count' => 1, 'day_of_month' => 22, 'start_date' => $this->on(-3, 22), 'end_date' => null, 'account_id' => null,
            'counter_account_id' => null, 'category_id' => $this->category('expense.subscriptions'), 'card_id' => $this->id('card:gold'),
            'investment_product_id' => null,
        ]));

        // The salary, the rent and the gym of this month are already confirmed; the rest waits to be.
        $occurrences = app(Occurrences::class);

        foreach ([[$salary, 'income.salary'], [$rent, 'expense.housing'], [$gym, null]] as [$recurrence, $category]) {
            $due = DB::table('v_occurrence_status')->where('user_id', $this->user)->where('recurrence_id', $recurrence)
                ->whereBetween('due_on', [$this->first(0), $this->today->toDateString()])->where('status', '!=', 'confirmed')->get(['id', 'due_on']);

            foreach ($due as $occurrence) {
                try {
                    $occurrences->confirm($this->user, $occurrence->id, ['record_id' => $this->id("confirm:{$occurrence->id}"), 'occurred_on' => $occurrence->due_on]);
                    $this->made++;
                } catch (Throwable) {
                    // Skipped by the person or already settled: leave it as it is.
                }
            }
        }
    }

    private function planning(): void
    {
        $budgets = app(BudgetWriter::class);

        foreach ([0, -1] as $month) {
            $first = $this->first($month);

            foreach ([
                ['expense.food', 150000], ['expense.transport', 60000], ['expense.leisure', 45000], ['expense.subscriptions', 15000],
                ['expense.shopping', 80000], ['expense.health', 70000],
            ] as [$category, $cents]) {
                $category = $this->category($category);
                $this->addWithId('budgets', BudgetWriter::id($this->user, $category, $first, 'BRL'), fn (string $id) => $budgets->put($this->user, $id, null, true, [
                    'category_id' => $category, 'month' => $first, 'currency' => 'BRL', 'amount_cents' => $cents,
                ]));
            }

            $pets = $this->id('category:pets');
            $this->addWithId('budgets', BudgetWriter::id($this->user, $pets, $first, 'BRL'), fn (string $id) => $budgets->put($this->user, $id, null, true, [
                'category_id' => $pets, 'month' => $first, 'currency' => 'BRL', 'amount_cents' => 20000,
            ]));
        }

        $first = $this->first(0);
        $plan = MonthlyPlanWriter::id($this->user, $first, 'BRL');
        $this->addWithId('monthly_plans', $plan, fn (string $id) => app(MonthlyPlanWriter::class)->put($this->user, $id, null, true, [
            'month' => $first, 'currency' => 'BRL', 'opening_available_cents' => 150000, 'note' => 'Fechar o mês no azul e manter o aporte.',
        ]));

        $items = app(PlanItemWriter::class);

        foreach ([
            ['salary', 'income', 'Salário', 850000, 'income.salary', null],
            ['freelance', 'income', 'Freelance previsto', 90000, 'income.freelance', null],
            ['rent', 'expense', 'Aluguel', 210000, 'expense.housing', null],
            ['market', 'expense', 'Mercado do mês', 140000, 'expense.food', null],
            ['cards', 'expense', 'Faturas dos cartões', 300000, null, null],
            ['treasury', 'investment_in', 'Aporte no Tesouro Selic', 60000, null, 'treasury'],
        ] as $order => [$key, $kind, $text, $cents, $category, $product]) {
            $this->add('monthly_plan_items', "plan-item:{$key}", fn (string $id) => $items->create($this->user, [
                'id' => $id, 'plan_id' => $plan, 'kind' => $kind, 'description' => $text, 'amount_cents' => $cents,
                'category_id' => $category === null ? null : $this->category($category),
                'investment_product_id' => $product === null ? null : $this->id("product:{$product}"), 'sort_order' => $order, 'course_id' => null,
            ]));
        }

        // A course becomes an item of the plan, as the study screen does.
        $course = $this->id('course:english');
        $item = $this->id('plan-item:course-english');

        if (! DB::table('monthly_plan_items')->where('user_id', $this->user)->where('id', $item)->exists()) {
            app(CoursePlanner::class)->plan($this->user, $course, ['month' => $first, 'item_id' => $item]);
            $this->made++;
        }
    }

    private function goals(): void
    {
        $goals = app(GoalWriter::class);
        $now = gmdate('Y-m-d\TH:i:s\Z');

        foreach ([
            // The one in focus follows the savings account on its own.
            ['reserve', 'Reserva de emergência', 3000000, 0, 1, null, $this->day(270), $this->id('account:savings'), null, [], []],
            ['trip', 'Viagem para Lisboa', 1200000, 480000, 2, 'https://example.com/lisboa', $this->day(240), null, null, [], []],
            ['notebook', 'Notebook novo', 850000, 120000, 3, 'https://example.com/notebook', null, null, null, [$this->id('task:research')], []],
            ['fii', 'Renda com fundos imobiliários', 500000, 0, 2, null, null, null, $this->id('product:fii'), [], []],
            ['english', 'Fluência em inglês', 24900, 6000, 2, null, $this->day(120), null, null, [$this->id('task:english')], [$this->id('course:english')]],
        ] as [$key, $name, $price, $saved, $priority, $link, $date, $account, $product, $tasks, $courses]) {
            $this->add('goals', "goal:{$key}", fn (string $id) => $goals->create($this->user, [
                'id' => $id, 'name' => $name, 'unit_price_cents' => $price, 'quantity' => 1, 'saved_cents' => $saved, 'currency' => 'BRL',
                'priority' => $priority, 'link' => $link, 'target_date' => $date, 'purchased_at' => null, 'account_id' => $account,
                'investment_product_id' => $product, 'task_ids' => $tasks, 'course_ids' => $courses,
            ]));
        }

        $this->add('goals', 'goal:monitor', fn (string $id) => $goals->create($this->user, [
            'id' => $id, 'name' => 'Monitor ultrawide', 'unit_price_cents' => 280000, 'quantity' => 1, 'saved_cents' => 280000, 'currency' => 'BRL',
            'priority' => 3, 'link' => null, 'target_date' => null, 'purchased_at' => $now, 'account_id' => null,
            'investment_product_id' => null, 'task_ids' => [], 'course_ids' => [],
        ]));
    }

    // ---- Tasks, studies, career, ideas ------------------------------------------------------

    private function tasks(): void
    {
        $writer = app(TaskWriter::class);

        $once = fn (string $key, string $title, ?string $due, string $area, array $extra = []) => $this->add('tasks', "task:{$key}", fn (string $id) => $writer->create($this->user, $extra + [
            'id' => $id, 'title' => $title, 'area' => $area, 'kind' => 'once', 'due_on' => $due, 'completed_on' => null, 'discarded_at' => null,
            'frequency' => null, 'weekdays' => null, 'times_per_week' => null, 'start_on' => null, 'ended_on' => null,
        ]));

        $once('ir', 'Separar os informes para o IR', $this->day(-3), 'Finanças', ['priority' => 1]);
        $once('cnh', 'Renovar a CNH', $this->day(-1), 'Pessoal', ['priority' => 2]);
        $once('iptu', 'Pagar o IPTU', $this->day(0), 'Casa', ['priority' => 1, 'checklist' => [['title' => 'Emitir a guia', 'done' => true], ['title' => 'Pagar no aplicativo', 'done' => false]]]);
        $once('budget', 'Revisar o orçamento do mês', $this->day(0), 'Finanças', ['start_time' => '19:30', 'duration_minutes' => 30]);
        $once('dentist', 'Marcar a consulta no dentista', $this->day(2), 'Saúde');
        $once('interview', 'Preparar a entrevista da Orbita Labs', $this->day(4), 'Carreira', ['start_time' => '09:00', 'duration_minutes' => 60, 'priority' => 1]);
        $once('research', 'Pesquisar modelos de notebook', null, 'Finanças');
        $once('rls', 'Estudar RLS no PostgreSQL', $this->day(0), 'Estudos', ['board_stage' => 'doing']);
        $once('slides', 'Montar a apresentação do projeto', $this->day(1), 'Carreira', ['board_stage' => 'doing']);
        $once('english', 'Fazer o teste de nivelamento de inglês', $this->day(6), 'Estudos');
        $cv = $once('cv', 'Enviar o currículo atualizado', $this->day(-2), 'Carreira');
        $profile = $once('profile', 'Atualizar o perfil profissional', $this->day(-5), 'Carreira');

        foreach ([[$cv, -2], [$profile, -4]] as [$id, $offset]) {
            $writer->mark($this->user, $id, ['done' => true, 'date' => $this->day($offset)]);
        }

        $routine = fn (string $key, string $title, string $area, array $rule) => $this->add('tasks', "task:{$key}", fn (string $id) => $writer->create($this->user, $rule + [
            'id' => $id, 'title' => $title, 'area' => $area, 'kind' => 'routine', 'due_on' => null, 'completed_on' => null, 'discarded_at' => null,
            'weekdays' => null, 'times_per_week' => null, 'start_on' => $this->day(-30), 'ended_on' => null,
        ]));

        $water = $routine('water', 'Beber dois litros de água', 'Saúde', ['frequency' => 'daily']);
        $read = $routine('read', 'Ler 30 minutos', 'Estudos', ['frequency' => 'weekdays']);
        $gym = $routine('workout', 'Treino na academia', 'Saúde', ['frequency' => 'weekly_count', 'times_per_week' => 3]);

        // A history that looks lived: a long streak of water, a few gaps in reading, three a week at the gym.
        $skipped = [-17, -9, -4];

        foreach (range(-29, -1) as $offset) {
            $date = $this->today->addDays($offset);

            if (! in_array($offset, $skipped, true)) {
                $this->tick($writer, $water, $date->toDateString());
            }

            if ($date->isWeekday() && $offset % 7 !== 0) {
                $this->tick($writer, $read, $date->toDateString());
            }

            if (in_array($date->dayOfWeekIso, [1, 3, 5], true) && $offset !== -3) {
                $this->tick($writer, $gym, $date->toDateString());
            }
        }

        $this->tick($writer, $water, $this->day(0));
    }

    private function tick(TaskWriter $writer, string $task, string $date): void
    {
        try {
            $writer->mark($this->user, $task, ['done' => true, 'date' => $date]);
        } catch (Throwable) {
            // A day the routine does not apply to: nothing to mark.
        }
    }

    private function study(): void
    {
        $courses = app(CourseWriter::class);

        foreach ([
            ['laravel', 'Laravel Avançado', 'Programação', 'Plataforma Nexo', 59700, 1, 'in_progress'],
            ['postgres', 'PostgreSQL na prática', 'Banco de dados', 'Plataforma Nexo', 34900, 2, 'in_progress'],
            ['english', 'Inglês para entrevistas', 'Idiomas', 'Escola Meridian', 24900, 2, 'wishlist'],
            ['architecture', 'Arquitetura de software', 'Programação', 'Plataforma Nexo', 79000, 3, 'wishlist'],
            ['git', 'Git avançado', 'Programação', null, 0, 3, 'done'],
            ['docker', 'Docker do zero', 'Infraestrutura', 'Escola Meridian', 19900, 3, 'paused'],
        ] as [$key, $name, $area, $platform, $price, $priority, $stage]) {
            $this->add('courses', "course:{$key}", fn (string $id) => $courses->create($this->user, [
                'id' => $id, 'name' => $name, 'area' => $area, 'platform' => $platform, 'link' => 'https://example.com/cursos/'.$key,
                'price_cents' => $price, 'currency' => 'BRL', 'priority' => $priority, 'stage' => $stage,
            ]));
        }

        $concepts = app(ConceptWriter::class);

        foreach ([
            ['rls', 'Row Level Security (RLS)', 'studying', ['postgres', 'segurança'], ['postgres'], [
                ['question' => 'O que o RLS faz?', 'answer' => 'Filtra as linhas de uma tabela por política, em cada consulta.'],
                ['question' => 'Como o app diz de quem são as linhas?', 'answer' => 'Com um parâmetro de sessão local à transação.'],
                ['question' => 'Por que forçar o RLS?', 'answer' => 'Para valer também para o dono da tabela.'],
            ]],
            ['index', 'Índices B-tree e GIN', 'studying', ['postgres', 'desempenho'], ['postgres'], [
                ['question' => 'Quando usar GIN?', 'answer' => 'Em busca dentro de JSON, arrays e texto.'],
                ['question' => 'O que o B-tree acelera?', 'answer' => 'Igualdade, intervalos e ordenação.'],
            ]],
            ['idempotency', 'Idempotência em APIs', 'mastered', ['api'], ['laravel'], [
                ['question' => 'O que é idempotência?', 'answer' => 'Repetir o pedido não muda o resultado.'],
                ['question' => 'Como garantir em um POST?', 'answer' => 'Com um id escolhido pelo cliente.'],
            ]],
            ['isolation', 'Transações e isolamento', 'studying', ['postgres'], ['postgres'], [
                ['question' => 'O que é read committed?', 'answer' => 'Cada comando vê o que já foi confirmado.'],
                ['question' => 'O que evita uma escrita perdida?', 'answer' => 'Travar a linha ou conferir a versão.'],
                ['question' => 'Para que serve FOR UPDATE?', 'answer' => 'Trava as linhas lidas até o fim da transação.'],
            ]],
            ['cache', 'Invalidação de cache', 'studying', ['arquitetura'], [], [
                ['question' => 'Por que invalidar é difícil?', 'answer' => 'Porque é preciso saber exatamente o que mudou.'],
            ]],
            ['cqrs', 'CQRS', 'want', ['arquitetura'], ['architecture'], []],
        ] as [$key, $title, $level, $tags, $linked, $cards]) {
            $this->add('concepts', "concept:{$key}", fn (string $id) => $concepts->create($this->user, [
                'id' => $id, 'title' => $title, 'note' => "Anotações sobre {$title}: resumo do que foi visto nas aulas e nos exercícios.",
                'sources' => ['https://example.com/leitura/'.$key], 'tags' => $tags, 'cards' => $cards, 'level' => $level,
                'course_ids' => array_map(fn (string $course) => $this->id("course:{$course}"), $linked), 'related_ids' => [],
            ]));
        }

        $concepts->review($this->user, $this->id('concept:idempotency'), ['remembered' => true]);

        // Cards waiting for review today. The writer schedules from the day they are made, so the
        // due date of these demo records is set directly.
        foreach (['rls', 'index', 'isolation'] as $n => $key) {
            DB::table('concepts')->where('user_id', $this->user)->where('id', $this->id("concept:{$key}"))
                ->where('last_reviewed_on', null)->update(['review_on' => $this->day(-$n), 'review_step' => 1, 'last_reviewed_on' => $this->day(-7 - $n)]);
        }
    }

    private function career(): void
    {
        $applications = app(ApplicationWriter::class);

        foreach ([
            ['orbita', 'Orbita Labs', 'Desenvolvedor Backend Pleno', 'interview', -12, $this->day(4), '10:00', 'R$ 12 a 14 mil', 'Marina (RH)', 'Segunda conversa com o time de plataforma.', []],
            ['nimbus', 'Nimbus Pagamentos', 'Engenheiro de Software', 'test', -8, null, null, null, 'Rafael (tech lead)', 'Teste técnico para entregar até sexta.', []],
            ['verde', 'Verde Energia', 'Desenvolvedor PHP Sênior', 'interview', -15, $this->day(9), '15:30', 'R$ 15 mil', null, 'Entrevista técnica e depois conversa com a gestão.', [['on' => $this->day(16), 'time' => '11:00']]],
            ['pixel', 'Studio Pixel', 'Desenvolvedor Full Stack', 'applied', -3, null, null, null, null, null, []],
            ['aurora', 'Fintech Aurora', 'Backend Engineer', 'offer', -25, $this->day(-4), '14:00', 'R$ 16 mil + bônus', 'Carla (RH)', 'Proposta recebida; responder em uma semana.', []],
            ['mercato', 'Mercato Digital', 'Desenvolvedor Backend', 'closed', -30, null, null, null, null, 'Processo encerrado pela empresa.', []],
            ['kappa', 'Kappa Tech', 'Desenvolvedor Laravel', 'applied', -1, null, null, null, null, null, []],
        ] as [$key, $company, $role, $stage, $applied, $interview, $time, $salary, $contacts, $notes, $more]) {
            $this->add('job_applications', "application:{$key}", fn (string $id) => $applications->create($this->user, [
                'id' => $id, 'company' => $company, 'role' => $role, 'stage' => $stage, 'link' => 'https://example.com/vagas/'.$key,
                'applied_on' => $this->day($applied), 'interview_on' => $interview, 'interview_time' => $time, 'salary' => $salary,
                'contacts' => $contacts, 'resume_name' => 'Currículo Backend 2026', 'resume_link' => null, 'notes' => $notes,
                'more_interviews' => $more,
            ]));
        }

        $achievements = app(AchievementWriter::class);

        foreach ([
            ['api', -40, 'Reduzi o tempo de resposta da API em 60%', 'A tela de extrato demorava mais de 3 segundos.', 'Revisei consultas e índices e passei a paginar por cursor.', 'Resposta média abaixo de 1 segundo.', ['desempenho', 'postgres']],
            ['migration', -90, 'Migração para PostgreSQL sem parar o sistema', 'O banco antigo estava no limite.', 'Planejei a migração em etapas, com cópia contínua e validação por amostra.', 'Troca feita de madrugada, sem perda de dados.', ['banco de dados']],
            ['mentoring', -20, 'Mentoria de duas pessoas júnior', null, 'Reuniões semanais e revisão de código.', 'As duas passaram a entregar sozinhas em três meses.', ['liderança']],
        ] as [$key, $offset, $title, $context, $action, $result, $tags]) {
            $this->add('achievements', "achievement:{$key}", fn (string $id) => $achievements->create($this->user, [
                'id' => $id, 'happened_on' => $this->day($offset), 'title' => $title, 'context' => $context, 'action' => $action,
                'result' => $result, 'tags' => $tags,
            ]));
        }
    }

    private function ideas(): void
    {
        $writer = app(IdeaWriter::class);

        foreach ([
            'Criar um painel de metas com o progresso de cada mês',
            'Estudar como funciona o planejamento de capacidade de um banco',
            'Escrever um post sobre idempotência em APIs',
            'Montar uma planilha de comparação de planos de saúde',
            'Aprender a tocar o primeiro tema de piano da lista',
            'Automatizar o backup semanal das fotos',
        ] as $n => $content) {
            $this->add('ideas', "idea:{$n}", fn (string $id) => $writer->create($this->user, ['id' => $id, 'content' => $content]));
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Auth\OwnerAccounts;
use App\Console\Commands\Concerns\HidesDatabaseErrors;
use App\Modules\Demo\DemoData;
use App\Support\Database\RoleGuard;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Fills one existing account with made-up, realistic data in every module, to look at the whole
 * system. Everything goes through the writers of the app, as the screens do, with the database
 * role of the application (no superuser). It never runs on the real stack (APP_ENV production).
 */
class DemoSeed extends Command
{
    use HidesDatabaseErrors;

    protected $signature = 'cortex:demo:seed {email : E-mail of an existing user}';

    protected $description = 'Fill a user with fictional demo data in all modules (safe to repeat; not for the real stack)';

    public function handle(OwnerAccounts $accounts, RoleGuard $guard, TenantContext $tenant): int
    {
        if (app()->environment('production')) {
            $this->error('Recusado: esta é a pilha real (APP_ENV=production). Os dados de demonstração só vão para a demo.');

            return self::FAILURE;
        }

        $violations = RoleGuard::violations($guard->inspect());

        if ($violations !== []) {
            $this->error('Recusado: o papel do banco não é o da aplicação ('.implode(', ', $violations).').');

            return self::FAILURE;
        }

        return $this->hidingDatabaseErrors(function () use ($accounts, $tenant): int {
            $id = $accounts->findId((string) $this->argument('email'));

            if ($id === null) {
                $this->error('Usuário não encontrado. Crie o usuário antes (cortex:user:create).');

                return self::FAILURE;
            }

            $made = $tenant->run($id, fn () => app(DemoData::class)->fill($id));

            $this->info($made === 0
                ? 'Nada a fazer: os dados de demonstração já estavam aqui.'
                : "Dados de demonstração criados: {$made} registros. Rodar de novo não duplica.");

            return self::SUCCESS;
        });
    }
}

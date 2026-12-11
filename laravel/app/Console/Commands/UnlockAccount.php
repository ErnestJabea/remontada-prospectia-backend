<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class UnlockAccount extends Command
{
    protected $signature = 'remontada:unlock-account {username : Identifiant exact du compte}';

    protected $description = 'Lève le blocage temporaire d’un seul compte sans changer son mot de passe ni ses droits.';

    public function handle(): int
    {
        return DB::transaction(function (): int {
            $user = DB::table('users')->where('username', trim($this->argument('username')))->lockForUpdate()->first();
            if (! $user) {
                $this->error('Compte introuvable. Aucune modification.');

                return self::FAILURE;
            }
            if (! $user->is_active) {
                $this->error('Compte désactivé : cette commande ne réactive pas les comptes.');

                return self::FAILURE;
            }
            DB::table('users')->where('id', $user->id)->update(['failed_login_attempts' => 0, 'blocked_until' => null]);
            DB::table('crm_audit_logs')->insert([
                'user_id' => $user->id,
                'action_type' => 'ACCOUNT_UNLOCK_CLI',
                'module_name' => 'auth',
                // Exécution locale Artisan, sans adresse de client HTTP.
                'ip_address' => '127.0.0.1',
                'old_value' => json_encode(['failed_login_attempts' => $user->failed_login_attempts, 'blocked_until' => $user->blocked_until]),
                'new_value' => json_encode(['failed_login_attempts' => 0, 'blocked_until' => null, 'source' => 'artisan', 'subject_user_id' => $user->id]),
            ]);
            $this->info('Blocage temporaire levé. Mot de passe, droits et protection de connexion conservés.');

            return self::SUCCESS;
        });
    }
}

<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Vérifie, sur le serveur et sans passer par le web, qu'une version est prête
 * à servir : PHP, .env, base de données (schéma compatible), dossiers
 * inscriptibles et réponse de l'API à travers toute la pile HTTP de Laravel.
 * Utilisé par deploy/pull-deploy.sh avant toute mise en ligne.
 */
class RemontadaCheck extends Command
{
    protected $signature = 'remontada:check';

    protected $description = 'Vérifie que cette version peut être mise en ligne (PHP, .env, base, droits, API).';

    private int $failures = 0;

    public function handle(): int
    {
        $production = app()->environment('production');

        // PHP
        $this->check(PHP_VERSION_ID >= 80300, 'PHP '.PHP_VERSION, 'PHP 8.3 minimum requis (actuel : '.PHP_VERSION.')');
        foreach (['pdo_mysql', 'mbstring', 'openssl', 'fileinfo', 'ctype', 'dom', 'tokenizer', 'xml'] as $ext) {
            $this->check(extension_loaded($ext), "extension $ext", "extension PHP $ext absente (MultiPHP / Select PHP Version)");
        }
        foreach (['gd', 'zip', 'intl', 'bcmath'] as $ext) {
            $this->warnUnless(extension_loaded($ext), "extension $ext", "extension PHP $ext absente (conseillée)");
        }

        // .env
        $this->check(filled(config('app.key')), 'APP_KEY', 'APP_KEY vide');
        $jwt = (string) config('remontada.jwt.secret');
        $refresh = (string) config('remontada.jwt.refresh_secret');
        $this->check(strlen($jwt) >= 32 && strlen($refresh) >= 32 && $jwt !== $refresh, 'secrets JWT',
            'JWT_SECRET et JWT_REFRESH_SECRET : 32 caractères minimum et différents');
        $origins = config('remontada.allowed_origins');
        $this->check($origins !== [], 'origines autorisées : '.implode(', ', $origins), 'FRONTEND_ORIGINS vide : les frontends seront refusés');
        if ($production) {
            $this->check(! config('app.debug'), 'APP_DEBUG=false', 'APP_DEBUG doit valoir false en production');
            $this->check(config('remontada.cookies.secure'), 'cookies sécurisés', 'COOKIE_SECURE doit valoir true en production');
            $insecure = array_filter($origins, fn ($o) => ! str_starts_with($o, 'https://') && ! preg_match('#^http://(localhost|127\.0\.0\.1)#', $o));
            $this->check($insecure === [], 'origines en https', 'origines non https : '.implode(', ', $insecure));
        } else {
            $this->warnUnless(false, '', 'APP_ENV='.app()->environment().' (production attendu sur le serveur)');
        }
        $mailer = config('mail.default');
        $this->warnUnless($mailer === 'smtp' && filled(config('mail.mailers.smtp.host')), "e-mails ($mailer)",
            "MAIL_MAILER=$mailer : aucun e-mail (codes de connexion, notifications) ne partira");

        // Dossiers
        foreach ([storage_path('framework/cache'), storage_path('framework/views'), storage_path('logs'), base_path('bootstrap/cache')] as $dir) {
            $this->check($this->writable($dir), 'inscriptible : '.$dir, 'dossier absent ou non inscriptible : '.$dir);
        }
        $uploads = (string) config('remontada.upload_root');
        $this->check($this->writable($uploads), 'pièces jointes : '.$uploads, "UPLOAD_ROOT absent ou non inscriptible : $uploads");

        // Base de données : connexion et schéma attendu par le code
        try {
            DB::select('SELECT 1');
            $this->line('  OK        base '.DB::connection()->getDatabaseName().' ('.DB::selectOne('SELECT VERSION() v')->v.')');
            $this->checkSchema();
        } catch (Throwable $e) {
            $this->check(false, '', 'connexion à la base impossible : '.$e->getMessage());
        }

        // API, à travers toute la pile HTTP (middlewares, routes, réponses)
        $this->checkHttp('/api/v1/health', 200, '"status":"ok"');
        $this->checkHttp('/api/v1/auth/me', 401, null);

        $this->newLine();
        if ($this->failures > 0) {
            $this->error("{$this->failures} point(s) bloquant(s) : version NON prête.");

            return self::FAILURE;
        }
        $this->info('Version prête.');

        return self::SUCCESS;
    }

    /**
     * Chaque table et colonne du schéma de référence doit exister, et chaque liste
     * de valeurs (ENUM) doit accepter au moins les valeurs attendues par le code.
     * Les ajouts (tables, colonnes, valeurs en plus) sont tolérés.
     */
    private function checkSchema(): void
    {
        $sql = (string) @file_get_contents(database_path('schema/baseline-node.sql'));
        preg_match_all('/CREATE TABLE `([^`]+)` \((.*?)\n\)/s', $sql, $tables, PREG_SET_ORDER);
        $actual = [];
        foreach (DB::select('SELECT TABLE_NAME t, COLUMN_NAME c, COLUMN_TYPE ty FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()') as $row) {
            $actual[$row->t][$row->c] = (string) $row->ty;
        }
        $missing = [];
        $enums = [];
        foreach ($tables as [, $table, $body]) {
            if (! isset($actual[$table])) {
                $missing[] = "table $table";

                continue;
            }
            preg_match_all('/^\s+`([^`]+)` (enum\([^)]*\)|\S+)/mi', $body, $cols, PREG_SET_ORDER);
            foreach ($cols as [, $col, $type]) {
                if (! isset($actual[$table][$col])) {
                    $missing[] = "$table.$col";
                } elseif ($absent = array_diff(self::enumValues($type), self::enumValues($actual[$table][$col]))) {
                    $enums[] = "$table.$col (".implode(', ', $absent).')';
                }
            }
        }
        $this->check($tables !== [] && $missing === [], 'schéma compatible ('.count($tables).' tables)',
            'schéma incomplet : '.implode(', ', array_slice($missing, 0, 15)).(count($missing) > 15 ? '…' : ''));
        $this->check($enums === [], 'listes de valeurs (ENUM) compatibles',
            'valeurs manquantes : '.implode(' ; ', array_slice($enums, 0, 10)).(count($enums) > 10 ? '…' : ''));
    }

    /** @return list<string> valeurs d'un type enum('A','B') ; [] pour tout autre type */
    private static function enumValues(string $type): array
    {
        if (! preg_match('/^enum\((.*)\)$/i', $type, $m)) {
            return [];
        }
        preg_match_all("/'((?:[^']|'')*)'/", $m[1], $values);

        return array_map(fn ($v) => str_replace("''", "'", $v), $values[1]);
    }

    /** Essai d'écriture réel : is_writable() se trompe sur certains systèmes de fichiers et ACL. */
    private function writable(string $dir): bool
    {
        if (! is_dir($dir)) {
            return false;
        }
        $probe = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.'.remontada-check-'.bin2hex(random_bytes(4));
        if (@file_put_contents($probe, 'ok') === false) {
            return false;
        }
        @unlink($probe);

        return true;
    }

    private function checkHttp(string $uri, int $status, ?string $contains): void
    {
        try {
            $response = app(Kernel::class)->handle(Request::create($uri, 'GET', server: ['HTTP_ACCEPT' => 'application/json']));
            $body = (string) $response->getContent();
            $ok = $response->getStatusCode() === $status && ($contains === null || str_contains($body, $contains));
            $this->check($ok, "GET $uri → $status", "GET $uri : ".$response->getStatusCode().' '.mb_substr($body, 0, 200));
        } catch (Throwable $e) {
            $this->check(false, '', "GET $uri : ".$e->getMessage());
        }
    }

    private function check(bool $ok, string $label, string $problem): void
    {
        if ($ok) {
            $this->line("  OK        $label");
        } else {
            $this->failures++;
            $this->line("  <fg=red>ÉCHEC</>     $problem");
        }
    }

    private function warnUnless(bool $ok, string $label, string $problem): void
    {
        $this->line($ok ? "  OK        $label" : "  <fg=yellow>ATTENTION</> $problem");
    }
}

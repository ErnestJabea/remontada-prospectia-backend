<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * remontada:check est la porte d'entrée de toute mise en ligne (pull-deploy.sh) :
 * il doit passer sur une installation saine et bloquer sinon.
 */
class ServerCheckTest extends TestCase
{
    public function test_healthy_installation_is_ready(): void
    {
        $uploads = storage_path('framework/testing/uploads');
        @mkdir($uploads, 0775, true);
        config(['remontada.upload_root' => $uploads]);

        $this->artisan('remontada:check')
            ->expectsOutputToContain('schéma compatible (52 tables)')
            ->expectsOutputToContain('GET /api/v1/health → 200')
            ->expectsOutputToContain('Version prête.')
            ->assertSuccessful();
    }

    public function test_missing_upload_folder_blocks_the_release(): void
    {
        config(['remontada.upload_root' => storage_path('framework/testing/absent-'.uniqid())]);

        $this->artisan('remontada:check')
            ->expectsOutputToContain('UPLOAD_ROOT absent ou non inscriptible')
            ->expectsOutputToContain('version NON prête')
            ->assertFailed();
    }

    public function test_weak_jwt_secret_blocks_the_release(): void
    {
        config(['remontada.jwt.secret' => 'court']);

        $this->artisan('remontada:check')
            ->expectsOutputToContain('JWT_SECRET et JWT_REFRESH_SECRET')
            ->assertFailed();
    }
}

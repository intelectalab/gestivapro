<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\ErrorEvent;
use App\Models\User;
use App\Support\Auth\MfaService;
use App\Support\Auth\Totp;
use App\Support\Files\Antivirus;
use App\Support\Ops\BackupCipher;
use App\Support\Ops\Backups;
use App\Support\Ops\ErrorLog;
use App\Support\Ops\Health;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * S5 · Copias de seguridad, salud y errores (F3 y F4): cifrado que detecta alteraciones, retención,
 * prueba de restauración, solo el superadministrador entra (y descarga con su código), /api/salud sin
 * detalles, aviso de caída una sola vez por incidente y errores sin datos personales.
 * pg_dump, pg_restore y psql se reemplazan por tests/fixtures/ops/fake_pg.php.
 */
class PlatformOpsTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = '';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        $fake = base_path('tests/fixtures/ops/fake_pg.php');
        config([
            'backup.dump_command' => [PHP_BINARY, $fake, 'dump'],
            'backup.restore_command' => [PHP_BINARY, $fake, 'restore'],
            'backup.psql_command' => [PHP_BINARY, $fake, 'psql'],
            'backup.key' => 'clave-de-prueba',
        ]);
        // El antivirus real (contenedor) no hace falta para probar la salud: aquí siempre responde.
        $this->app->instance(Antivirus::class, new class extends Antivirus
        {
            public function ping(): bool
            {
                return true;
            }
        });
    }

    public function test_the_cipher_round_trips_and_detects_tampering(): void
    {
        $dir = sys_get_temp_dir().'/tfa-cipher-'.uniqid();
        mkdir($dir);
        $plain = random_bytes(2_500_000); // tres bloques
        file_put_contents("$dir/a", $plain);
        $cipher = new BackupCipher(str_repeat('k', 32));

        $cipher->encryptFile("$dir/a", "$dir/b");
        $this->assertStringNotContainsString(substr($plain, 0, 64), (string) file_get_contents("$dir/b"));
        $cipher->decryptFile("$dir/b", "$dir/c");
        $this->assertSame($plain, file_get_contents("$dir/c"));

        // Un byte cambiado, un bloque cortado o la clave equivocada: no se abre.
        $bytes = (string) file_get_contents("$dir/b");
        $bytes[100] = chr(ord($bytes[100]) ^ 1);
        file_put_contents("$dir/d", $bytes);
        $this->assertDecryptFails($cipher, "$dir/d");
        file_put_contents("$dir/e", substr((string) file_get_contents("$dir/b"), 0, 6 + 32 + 1048576 + 16));
        $this->assertDecryptFails($cipher, "$dir/e");
        $this->assertDecryptFails(new BackupCipher(str_repeat('x', 32)), "$dir/b");
        $this->assertFileDoesNotExist("$dir/out");

        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
    }

    public function test_a_backup_is_encrypted_verified_and_the_password_never_goes_on_the_command_line(): void
    {
        config(['backup.connection.password' => 'clave-secreta-db']);
        $backups = app(Backups::class);
        $this->assertNotContains('clave-secreta-db', $backups->command('dump_command'));

        $backup = $backups->create('manual', null, 'antes de actualizar');
        $this->assertSame('ok', $backup->status);
        $stored = Storage::disk('local')->path($backup->file);
        $this->assertStringStartsWith(BackupCipher::MAGIC, (string) file_get_contents($stored, false, null, 0, 6));
        $this->assertStringNotContainsString('PGDMP-FALSO', (string) file_get_contents($stored));
        $this->assertSame(hash_file('sha256', $stored), $backup->sha256);

        // El contenido descifrado es lo que devolvió pg_dump, con la contraseña recibida por entorno.
        $plain = $backups->decrypt($stored);
        $this->assertStringStartsWith('PGDMP-FALSO|clave-secreta-db|-c app.bypass_rls=on|', (string) file_get_contents($plain));
        unlink($plain);

        $backups->verify($backup);
        $this->assertTrue($backup->fresh()->restore_ok);
        $this->assertStringContainsString('63 tablas y 2 organizaciones', $backup->fresh()->restore_detail);
    }

    public function test_a_failed_dump_is_recorded_without_the_password(): void
    {
        config(['backup.dump_command' => [PHP_BINARY, base_path('tests/fixtures/ops/fake_pg.php'), 'fail']]);
        $backup = app(Backups::class)->create('automatica');

        $this->assertSame('fallo', $backup->status);
        $this->assertNull($backup->file);
        $this->assertStringContainsString('connection to server failed', $backup->error);
        $this->artisan('tfa:backup')->assertFailed();
    }

    public function test_retention_keeps_14_daily_8_weekly_and_10_manual(): void
    {
        $make = function (string $origin, bool $weekly, int $daysAgo): Backup {
            $path = "backups/b-{$origin}-{$daysAgo}.tfabak";
            Storage::disk('local')->put($path, 'x');
            $b = new Backup(['origin' => $origin, 'weekly' => $weekly, 'status' => 'ok', 'file' => $path, 'bytes' => 1]);
            $b->created_at = now()->subDays($daysAgo);
            $b->save();

            return $b;
        };
        for ($day = 1; $day <= 80; $day++) {
            $make('automatica', $day % 7 === 0, $day);
        }
        for ($i = 1; $i <= 12; $i++) {
            $make('manual', false, $i);
        }

        app(Backups::class)->prune();

        $automatic = Backup::where('origin', 'automatica')->get();
        $this->assertSame(14 + 6, $automatic->count()); // 14 más recientes (2 semanales entre ellas) + 6 semanales más viejas
        $this->assertSame(8, $automatic->where('weekly', true)->count());
        $this->assertSame(10, Backup::where('origin', 'manual')->count());
        Storage::disk('local')->assertMissing('backups/b-automatica-15.tfabak');
        Storage::disk('local')->assertExists('backups/b-automatica-56.tfabak');
        Storage::disk('local')->assertMissing('backups/b-automatica-63.tfabak');
    }

    public function test_only_the_superadmin_sees_backups_and_downloads_need_a_valid_code(): void
    {
        $org = $this->makeOrg('gsc', 'GSC', 'interna');
        $admin = $this->makeMember($org, 'admin');
        $backup = app(Backups::class)->create('manual');

        $this->actingInOrg($admin, $org)->getJson('/api/plataforma/copias')->assertForbidden();
        $this->postJson('/api/plataforma/copias')->assertForbidden();
        $this->postJson("/api/plataforma/copias/{$backup->id}/descargar", ['code' => '000000'])->assertForbidden();
        $this->getJson('/api/plataforma/salud')->assertForbidden();

        $super = $this->superadmin();
        $this->actingAs($super)->getJson('/api/plataforma/copias')->assertOk()
            ->assertJsonPath('data.backups.0.id', $backup->id)
            ->assertJsonStructure(['data' => ['health', 'errors', 'keep']]);

        $this->postJson("/api/plataforma/copias/{$backup->id}/descargar", [])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson("/api/plataforma/copias/{$backup->id}/descargar", ['code' => '000000'])->assertStatus(422);
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'platform.backup_download_failed')->exists()));
        $this->postJson('/api/plataforma/copias/99999/descargar', ['code' => '123456'])->assertNotFound();

        $response = $this->post("/api/plataforma/copias/{$backup->id}/descargar", ['code' => $this->nextCode()]);
        $response->assertOk();
        $this->assertStringContainsString('.tfabak', (string) $response->headers->get('content-disposition'));
        $this->assertTrue($this->asSystem(fn () => AuditLog::where('action', 'platform.backup_download')->where('subject_id', (string) $backup->id)->exists()));

        $this->postJson('/api/plataforma/copias', ['note' => 'antes de actualizar'])->assertCreated();
        $this->assertSame(2, Backup::count());
    }

    public function test_the_public_health_endpoint_gives_no_details(): void
    {
        $body = $this->getJson('/api/salud')->assertStatus(503)->json(); // sin copias todavía
        $this->assertSame(['ok' => false], $body);

        $backup = app(Backups::class)->create('automatica');
        app(Backups::class)->verify($backup);
        $this->assertSame(['ok' => true], $this->getJson('/api/salud')->assertOk()->json());
    }

    public function test_health_warns_once_per_incident_and_when_it_recovers(): void
    {
        User::factory()->create(['is_platform_admin' => true, 'email' => 'super@taskflow.test']);
        $health = app(Health::class);

        $state = $health->run(); // sin copias: falla
        $this->assertFalse($state['ok']);
        $this->assertTrue($state['notified']);
        $this->assertFalse($health->run()['notified']);
        $this->assertFalse($health->run()['notified']);
        Mail::assertSent(NoticeMail::class, 1);

        $backup = app(Backups::class)->create('automatica');
        app(Backups::class)->verify($backup);
        $state = $health->run();
        $this->assertTrue($state['ok']);
        $this->assertTrue($state['notified']);
        Mail::assertSent(NoticeMail::class, 2);
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => $m->subjectLine === 'Sello de Software se recuperó');

        // Una copia de hace más de 26 horas vuelve a fallar.
        Backup::query()->update(['created_at' => now()->subHours(30)]);
        $this->assertFalse($health->run()['ok']);
        Mail::assertSent(NoticeMail::class, 3);
    }

    public function test_health_fails_when_the_antivirus_does_not_respond(): void
    {
        $backup = app(Backups::class)->create('automatica');
        app(Backups::class)->verify($backup);
        $this->app->instance(Antivirus::class, new class extends Antivirus
        {
            public function ping(): bool
            {
                return false;
            }
        });

        $state = app(Health::class)->run();
        $this->assertFalse($state['ok']);
        $antivirus = collect($state['checks'])->firstWhere('key', 'antivirus');
        $this->assertFalse($antivirus['ok']);
        $this->assertStringContainsString('No responde', $antivirus['detail']);
        $this->assertSame(['ok' => false], $this->getJson('/api/salud')->assertStatus(503)->json());
    }

    public function test_errors_are_grouped_without_personal_data(): void
    {
        $throw = fn (string $m) => new RuntimeException($m);
        ErrorLog::capture($throw('No se encontró ana@cliente.pe con la clave "abc123" en el pedido 99812'));
        ErrorLog::capture($throw('No se encontró luis@cliente.pe con la clave "zzz" en el pedido 10001'));

        $this->assertSame(1, ErrorEvent::count());
        $event = ErrorEvent::first();
        $this->assertSame(2, $event->count);
        $this->assertStringNotContainsString('@cliente.pe', $event->message);
        $this->assertStringNotContainsString('zzz', $event->message);
        $this->assertStringNotContainsString('10001', $event->message);
        $this->assertSame('tests/Feature/PlatformOpsTest.php', $event->file);

        // Si la base no responde, no rompe nada.
        $default = config('database.default');
        config(['database.default' => 'no-existe']);
        ErrorLog::capture($throw('otra'));
        config(['database.default' => $default]);
        $this->assertSame(1, ErrorEvent::count());
    }

    private function assertDecryptFails(BackupCipher $cipher, string $file): void
    {
        try {
            $cipher->decryptFile($file, dirname($file).'/out');
            $this->fail('Debió fallar al descifrar.');
        } catch (RuntimeException) {
            $this->assertFileDoesNotExist(dirname($file).'/out');
        }
    }

    private function superadmin(): User
    {
        $user = User::factory()->create(['is_platform_admin' => true]);
        $mfa = app(MfaService::class);
        $this->secret = $mfa->start($user);
        $mfa->enable($user, Totp::code($this->secret, intdiv(time(), 30)));

        return $user->fresh();
    }

    /** El código de la app no se puede reusar: se usa el del paso siguiente (dentro de la tolerancia). */
    private function nextCode(): string
    {
        return Totp::code($this->secret, intdiv(time(), 30) + 1);
    }
}

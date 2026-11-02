<?php

use App\Support\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S14 · Venta del SaaS.
 *
 * De la plataforma (sin org_id, sin seguridad por filas; las edita solo el superadministrador):
 * planes, textos legales, registros por confirmar, series de comprobantes y el registro público
 * de informes de auditoría de organizaciones ya borradas.
 * De cada organización (con seguridad por filas): pagos, comprobantes y aceptaciones de textos legales.
 */
return new class extends Migration
{
    private const TABLES = ['billing_payments', 'billing_invoices', 'org_consents'];

    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->string('key', 20)->primary(); // prueba | basico | profesional | empresa | interno
            $table->string('name', 60);
            $table->decimal('price_month', 10, 2)->nullable(); // con IGV
            $table->decimal('price_year', 10, 2)->nullable();
            $table->jsonb('limits'); // users, projects, assets, scan_minutes, storage_gb (nulo = sin límite)
            $table->jsonb('features'); // audits, portal, coverage, cloud
            $table->boolean('public')->default(true); // se ofrece en «Elige tu plan»
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->string('plan_key', 20)->nullable(); // nulo en la interna y las dedicadas
            $table->string('billing_state', 10)->nullable(); // prueba | activa | atrasada | vencida | cerrada
            $table->string('billing_cycle', 7)->default('mensual'); // mensual | anual
            $table->string('pending_plan_key', 20)->nullable(); // bajar de plan: entra en el próximo cobro
            $table->date('paid_until')->nullable();
            $table->date('past_due_since')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->date('delete_after')->nullable();
            $table->string('billing_email', 255)->nullable();
            $table->string('billing_dni', 8)->nullable(); // boleta con DNI (opcional)
            $table->string('mp_preapproval_id', 64)->nullable(); // suscripción de cobro automático
            $table->string('mp_preapproval_status', 20)->nullable();
        });

        Schema::create('legal_documents', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 12); // terminos | privacidad | tratamiento
            $table->string('version', 10);
            $table->text('body');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['kind', 'version']);
        });

        Schema::create('signups', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->string('ruc', 11);
            $table->string('business_name', 150);
            $table->string('name', 120);
            $table->string('email', 255);
            $table->string('password_hash', 255)->nullable(); // se borra al confirmar
            $table->jsonb('accepted'); // {terminos: '1.0', privacidad: '1.0', tratamiento: '1.0'}
            $table->string('ip', 45)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignUuid('org_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->timestamps();
            $table->index('ruc');
        });

        Schema::create('org_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 12);
            $table->string('version', 10);
            $table->string('ip', 45)->nullable();
            $table->timestamp('accepted_at');
        });

        Schema::create('billing_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('kind', 15); // suscripcion | periodo | transferencia
            $table->string('plan_key', 20);
            $table->string('plan_name', 60);
            $table->string('cycle', 7); // mensual | anual
            $table->decimal('amount', 10, 2);
            $table->char('currency', 3)->default('PEN');
            $table->string('status', 12)->default('pendiente'); // pendiente | aprobado | rechazado | reembolsado | vencido
            $table->string('method', 15)->nullable(); // tarjeta | yape | saldo | transferencia | otro
            $table->string('gateway_ref', 120)->nullable(); // preferencia o suscripción de Mercado Pago
            $table->string('gateway_payment_id', 64)->nullable()->unique(); // pago en Mercado Pago (evita aplicar dos veces el mismo aviso)
            $table->string('checkout_url', 500)->nullable();
            $table->string('note', 500)->nullable(); // transferencia: número de operación o detalle
            $table->string('invoice_type', 7)->default('factura'); // factura | boleta (lo elige quien paga)
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['org_id', 'status']);
        });

        Schema::create('billing_series', function (Blueprint $table) {
            $table->string('series', 4)->primary();
            $table->unsignedInteger('last_number');
        });

        Schema::create('billing_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained('billing_payments')->nullOnDelete();
            $table->foreignId('reference_id')->nullable()->constrained('billing_invoices')->nullOnDelete(); // nota de crédito → comprobante que corrige
            $table->string('type', 12); // factura | boleta | nota_credito
            $table->char('series', 4);
            $table->unsignedInteger('number');
            $table->char('customer_doc_type', 1); // 6 RUC · 1 DNI · 0 sin documento
            $table->string('customer_doc', 11)->nullable();
            $table->string('customer_name', 150);
            $table->string('customer_address', 255)->nullable();
            $table->string('customer_email', 255)->nullable();
            $table->string('description', 255);
            $table->decimal('subtotal', 10, 2);
            $table->decimal('igv', 10, 2);
            $table->decimal('total', 10, 2);
            $table->char('currency', 3)->default('PEN');
            $table->string('reason', 255)->nullable(); // motivo de la nota de crédito
            $table->string('status', 10)->default('pendiente'); // pendiente | enviado | aceptado | observado | rechazado | anulado
            $table->string('sunat_code', 4)->nullable(); // estado_documento de Mifact (101…108)
            $table->string('sunat_message', 500)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('pdf_path', 255)->nullable();
            $table->string('xml_path', 255)->nullable();
            $table->string('cdr_path', 255)->nullable();
            $table->date('issued_on');
            $table->timestamp('emailed_at')->nullable();
            $table->timestamps();
            $table->unique(['series', 'number']);
            $table->index(['status', 'next_attempt_at']);
        });

        // S14-6: la verificación pública de un informe sigue funcionando aunque la organización se haya borrado.
        Schema::create('report_records', function (Blueprint $table) {
            $table->string('token', 64)->primary();
            $table->jsonb('data'); // lo mismo que muestra /verificar (sin datos de la organización más allá del emisor y el cliente)
            $table->timestamp('created_at')->useCurrent();
        });

        foreach (self::TABLES as $table) {
            Rls::enable($table);
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            // Al borrar una organización (S14-2, S14-6) todo lo suyo se va en cascada. Estas claves eran RESTRICT,
            // que se revisa fila por fila en medio de la cascada; NO ACTION se revisa al final de la sentencia.
            foreach ([
                ['memberships', 'role_id'], ['project_members', 'role_id'], ['issues', 'type_id'], ['issues', 'status_id'],
                ['deployments', 'environment_id'], ['forms', 'type_id'], ['audit_reports', 'audit_id'],
            ] as [$t, $c]) {
                $this->noAction($t, $c);
            }

            // Un informe emitido no se borra… salvo cuando se borra toda su organización (queda su registro público).
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION audit_reports_locked() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        IF current_setting('app.purging_org', true) = OLD.org_id::text THEN
                            RETURN OLD;
                        END IF;
                        RAISE EXCEPTION 'Un informe de auditoría emitido no se borra';
                    END IF;
                    IF (NEW.org_id, NEW.audit_id, NEW.version, NEW.token, NEW.sha256, NEW.path, NEW.snapshot::text, NEW.score, NEW.verdict, NEW.issued_by_name, NEW.issued_at, NEW.valid_until)
                       IS DISTINCT FROM
                       (OLD.org_id, OLD.audit_id, OLD.version, OLD.token, OLD.sha256, OLD.path, OLD.snapshot::text, OLD.score, OLD.verdict, OLD.issued_by_name, OLD.issued_at, OLD.valid_until) THEN
                        RAISE EXCEPTION 'Un informe de auditoría emitido no se cambia: una corrección es una versión nueva';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
            SQL);

            // Igual la bitácora y los despliegues firmados: solo se borran junto con toda su organización.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION audit_logs_append_only() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' AND OLD.org_id IS NOT NULL AND current_setting('app.purging_org', true) = OLD.org_id::text THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'La bitácora no se modifica ni se borra';
                END;
                $$ LANGUAGE plpgsql;
            SQL);
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION deployments_signed_fields() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        IF current_setting('app.purging_org', true) = OLD.org_id::text THEN
                            RETURN OLD;
                        END IF;
                        RAISE EXCEPTION 'Un despliegue registrado no se borra';
                    END IF;
                    IF (NEW.org_id, NEW.project_id, NEW.environment_id, NEW.version_label, NEW.commit_sha, NEW.artifact_sha256, NEW.source, NEW.deployed_by, NEW.deployed_at, NEW.mfa_confirmed, NEW.signature)
                       IS DISTINCT FROM
                       (OLD.org_id, OLD.project_id, OLD.environment_id, OLD.version_label, OLD.commit_sha, OLD.artifact_sha256, OLD.source, OLD.deployed_by, OLD.deployed_at, OLD.mfa_confirmed, OLD.signature) THEN
                        RAISE EXCEPTION 'Lo firmado de un despliegue no se modifica';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
            SQL);
        }

        $this->seedPlans();
        $this->seedLegal();

        // Las organizaciones SaaS que ya existían empiezan su prueba hoy (o siguen con la fecha que tenían).
        DB::table('organizations')->where('kind', 'saas')->update([
            'plan_key' => 'prueba', 'billing_state' => 'prueba',
            'trial_ends_on' => DB::raw("COALESCE(trial_ends_on, CURRENT_DATE + INTERVAL '14 days')"),
        ]);
    }

    public function down(): void
    {
        foreach (['report_records', 'billing_invoices', 'billing_series', 'billing_payments', 'org_consents', 'signups', 'legal_documents'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['plan_key', 'billing_state', 'billing_cycle', 'pending_plan_key', 'paid_until', 'past_due_since', 'closed_at', 'delete_after', 'billing_email', 'billing_dni', 'mp_preapproval_id', 'mp_preapproval_status']);
        });
        Schema::dropIfExists('plans');
    }

    private function noAction(string $table, string $column): void
    {
        $name = DB::selectOne(<<<'SQL'
            SELECT c.conname FROM pg_constraint c
            JOIN pg_class t ON t.oid = c.conrelid
            JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY (c.conkey)
            WHERE c.contype = 'f' AND t.relname = ? AND a.attname = ? AND t.relnamespace = to_regnamespace(current_schema())
        SQL, [$table, $column])?->conname;
        if (! $name) {
            return;
        }
        $ref = DB::selectOne('SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = ? AND connamespace = to_regnamespace(current_schema())', [$name])->def;
        DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} ".str_replace('ON DELETE RESTRICT', 'ON DELETE NO ACTION', $ref));
    }

    /** S14-3: planes con precios de prueba (D-05). Límites nulos = sin límite. */
    private function seedPlans(): void
    {
        $all = ['audits' => true, 'portal' => true, 'coverage' => true, 'cloud' => true];
        $pro = ['audits' => true, 'portal' => true, 'coverage' => false, 'cloud' => false];
        $rows = [
            ['prueba', 'Prueba gratuita', null, null, ['users' => 10, 'projects' => 20, 'assets' => 40, 'scan_minutes' => 600, 'storage_gb' => 5], $pro, false, 0],
            ['basico', 'Básico', 99, 990, ['users' => 3, 'projects' => 1, 'assets' => 5, 'scan_minutes' => 120, 'storage_gb' => 1], ['audits' => false, 'portal' => false, 'coverage' => false, 'cloud' => false], true, 1],
            ['profesional', 'Profesional', 299, 2990, ['users' => 10, 'projects' => 20, 'assets' => 40, 'scan_minutes' => 600, 'storage_gb' => 5], $pro, true, 2],
            ['empresa', 'Empresa', 799, 7990, ['users' => 50, 'projects' => null, 'assets' => 200, 'scan_minutes' => 3000, 'storage_gb' => 50], $all, true, 3],
            ['interno', 'Uso interno', null, null, ['users' => null, 'projects' => null, 'assets' => null, 'scan_minutes' => null, 'storage_gb' => null], $all, false, 4],
        ];
        foreach ($rows as [$key, $name, $month, $year, $limits, $features, $public, $sort]) {
            DB::table('plans')->insert(['key' => $key, 'name' => $name, 'price_month' => $month, 'price_year' => $year, 'limits' => json_encode($limits), 'features' => json_encode($features), 'public' => $public, 'sort' => $sort, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Textos de ejemplo (versión 1.0): el registro sigue apagado hasta que asesoría legal apruebe los reales. */
    private function seedLegal(): void
    {
        $texts = [
            'terminos' => "TEXTO DE EJEMPLO, pendiente de aprobación por asesoría legal.\nTérminos y condiciones de uso de Sello de Software: servicio por suscripción para gestionar proyectos de software, revisar su seguridad y emitir informes de auditoría.",
            'privacidad' => "TEXTO DE EJEMPLO, pendiente de aprobación por asesoría legal.\nPolítica de privacidad: qué datos personales se recogen, para qué se usan, cuánto tiempo se guardan y cómo ejercer los derechos de acceso, rectificación, cancelación y oposición.",
            'tratamiento' => "TEXTO DE EJEMPLO, pendiente de aprobación por asesoría legal.\nAcuerdo de tratamiento de datos personales (Ley 29733 y su reglamento): la organización cliente es titular del banco de datos y Sello de Software actúa como encargado del tratamiento.",
        ];
        foreach ($texts as $kind => $body) {
            DB::table('legal_documents')->insert(['kind' => $kind, 'version' => '1.0', 'body' => $body, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
};

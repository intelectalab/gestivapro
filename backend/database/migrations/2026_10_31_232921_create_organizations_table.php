<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Organizaciones: la interna (GSC), los clientes SaaS y las instalaciones dedicadas.
 * Esta tabla no lleva RLS: es la lista que resuelve a qué organización pertenece cada pedido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug', 63)->unique();
            $table->string('name', 150);
            $table->string('kind', 12)->default('saas'); // interna | saas | dedicada
            $table->string('status', 12)->default('activa'); // activa | suspendida | cerrada
            $table->string('ruc', 11)->nullable();
            $table->string('billing_name', 150)->nullable();
            $table->string('billing_address', 255)->nullable();
            $table->string('custom_domain', 150)->nullable()->unique();
            $table->date('trial_ends_on')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organizations');
    }
};

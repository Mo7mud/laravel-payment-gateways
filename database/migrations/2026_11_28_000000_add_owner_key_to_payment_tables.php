<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Mo7mud\LaravelPaymentGateway\Support\PackageConfig;
use Mo7mud\LaravelPaymentGateway\Support\SchemaGuard;

/**
 * The owner of each row (a tenant's public key), empty without one, so a
 * multi-tenant application keeps every owner's payments apart. Existing rows
 * get an empty owner and keep working as before. Webhook deduplication is per
 * owner, since each owner has its own gateway account.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['payments', 'refunds', 'webhook_events'] as $logical) {
            SchemaGuard::assertOwned($logical);
            $name = PackageConfig::table($logical);

            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->string('owner_key', 64)->default('')->after('id');
                $table->index('owner_key', $name.'_owner_index');
            });
        }

        $events = PackageConfig::table('webhook_events');
        Schema::table($events, function (Blueprint $table) use ($events): void {
            $table->dropUnique($events.'_gateway_event_id_unique');
            $table->unique(['owner_key', 'gateway', 'event_id'], $events.'_owner_event_unique');
        });
    }

    public function down(): void
    {
        $events = PackageConfig::table('webhook_events');
        Schema::table($events, function (Blueprint $table) use ($events): void {
            $table->dropUnique($events.'_owner_event_unique');
            $table->unique(['gateway', 'event_id'], $events.'_gateway_event_id_unique');
        });

        foreach (['payments', 'refunds', 'webhook_events'] as $logical) {
            $name = PackageConfig::table($logical);

            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->dropIndex($name.'_owner_index');
                $table->dropColumn('owner_key');
            });
        }
    }
};

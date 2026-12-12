<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Webhooks use an outbox. A booking change writes a webhook_events row and
     * one webhook_deliveries row per subscribed endpoint in the same transaction
     * as the change, so a change is never committed without its event (or the
     * reverse). The webhooks:work worker sends pending deliveries later.
     *
     * No unique or exclusion index is added to bookings, so the order in which
     * Postgres checks those (see the cancellation migration) is unchanged.
     */
    public function up(): void
    {
        DB::statement("CREATE TABLE webhook_endpoints (
            id bigserial PRIMARY KEY,
            tenant_id bigint NOT NULL REFERENCES tenants(id),
            url varchar(2048) NOT NULL,
            events jsonb NOT NULL CHECK (jsonb_typeof(events) = 'array'),
            secret text NOT NULL,
            description varchar(255) NULL,
            disabled_at timestamptz NULL,
            created_at timestamptz NULL,
            updated_at timestamptz NULL
        )");
        DB::statement('CREATE INDEX webhook_endpoints_tenant_id_index ON webhook_endpoints (tenant_id)');

        DB::statement('CREATE TABLE webhook_events (
            id bigserial PRIMARY KEY,
            uuid uuid NOT NULL DEFAULT gen_random_uuid() UNIQUE,
            tenant_id bigint NOT NULL REFERENCES tenants(id),
            type varchar(64) NOT NULL,
            payload jsonb NOT NULL,
            created_at timestamptz NOT NULL DEFAULT clock_timestamp()
        )');
        DB::statement('CREATE INDEX webhook_events_created_at_index ON webhook_events (created_at)');

        DB::statement("CREATE TABLE webhook_deliveries (
            id bigserial PRIMARY KEY,
            event_id bigint NOT NULL REFERENCES webhook_events(id) ON DELETE CASCADE,
            endpoint_id bigint NOT NULL REFERENCES webhook_endpoints(id) ON DELETE CASCADE,
            status varchar(16) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'delivered', 'failed')),
            attempts smallint NOT NULL DEFAULT 0,
            next_attempt_at timestamptz NULL,
            last_attempt_at timestamptz NULL,
            last_status_code smallint NULL,
            last_error varchar(500) NULL,
            delivered_at timestamptz NULL,
            created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
            CHECK ((status = 'pending') = (next_attempt_at IS NOT NULL))
        )");
        DB::statement("CREATE INDEX webhook_deliveries_due_index ON webhook_deliveries (next_attempt_at) WHERE status = 'pending'");
        DB::statement('CREATE INDEX webhook_deliveries_endpoint_id_index ON webhook_deliveries (endpoint_id, id DESC)');
        DB::statement('CREATE INDEX webhook_deliveries_event_id_index ON webhook_deliveries (event_id)');

        // The worker finds lapsed holds across every resource to report them on time.
        DB::statement("CREATE INDEX bookings_held_expires_at_index ON bookings (expires_at) WHERE status = 'held'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX bookings_held_expires_at_index');
        DB::statement('DROP TABLE webhook_deliveries');
        DB::statement('DROP TABLE webhook_events');
        DB::statement('DROP TABLE webhook_endpoints');
    }
};

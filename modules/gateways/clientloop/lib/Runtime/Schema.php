<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Runtime;

use WHMCS\Database\Capsule;

/** The module's own tables. A gateway module has no install step, so they are made on first use. */
final class Schema
{
    public const CONTACTS = 'mod_clientloop_contacts';
    public const SESSIONS = 'mod_clientloop_sessions';
    public const ATTEMPTS = 'mod_clientloop_attempts';
    public const EVENTS = 'mod_clientloop_events';
    public const APPLIED = 'mod_clientloop_applied';

    private static bool $checked = false;

    public static function ensure(): void
    {
        if (self::$checked) {
            return;
        }
        $schema = Capsule::schema();

        if (!$schema->hasTable(self::CONTACTS)) {
            $schema->create(self::CONTACTS, function ($table) {
                $table->increments('id');
                $table->string('environment', 16);
                $table->string('org_id', 64);
                $table->unsignedInteger('client_id');
                $table->string('contact_id', 64);
                $table->timestamps();
                $table->unique(['environment', 'org_id', 'client_id'], 'clientloop_contact');
            });
        }
        if (!$schema->hasTable(self::SESSIONS)) {
            $schema->create(self::SESSIONS, function ($table) {
                $table->increments('id');
                $table->string('environment', 16);
                $table->string('org_id', 64);
                $table->string('session_id', 64)->unique();
                $table->unsignedInteger('client_id');
                $table->unsignedInteger('invoice_id')->nullable();
                $table->string('amount', 20);
                $table->string('currency', 3);
                $table->string('state', 16)->default('open');
                $table->string('payment_id', 64)->nullable()->index();
                $table->string('payment_method_id', 64)->nullable();
                $table->timestamps();
                $table->index(['client_id', 'invoice_id', 'state'], 'clientloop_session_lookup');
            });
        }
        if (!$schema->hasTable(self::ATTEMPTS)) {
            $schema->create(self::ATTEMPTS, function ($table) {
                $table->increments('id');
                $table->string('environment', 16);
                $table->string('org_id', 64);
                $table->string('kind', 16);
                $table->unsignedInteger('invoice_id');
                $table->string('idempotency_key', 96)->unique();
                $table->string('fingerprint', 64);
                $table->string('amount', 20);
                $table->string('outcome', 16);
                $table->string('payment_id', 64)->nullable()->index();
                $table->string('payment_method_id', 64)->nullable();
                $table->string('reference', 64)->nullable();
                $table->timestamps();
                $table->index(['kind', 'invoice_id'], 'clientloop_attempt_lookup');
            });
        }
        if (!$schema->hasTable(self::EVENTS)) {
            $schema->create(self::EVENTS, function ($table) {
                $table->increments('id');
                $table->string('event_id', 96)->unique();
                $table->string('type', 64);
                $table->timestamps();
            });
        }
        if (!$schema->hasTable(self::APPLIED)) {
            $schema->create(self::APPLIED, function ($table) {
                $table->increments('id');
                $table->string('payment_id', 64)->unique();
                $table->unsignedInteger('invoice_id');
                $table->timestamps();
            });
        }
        self::$checked = true;
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cash register journal (décret 2019-1126): tickets and daily closings that can
 * only be added, refunds as opposite tickets, and the log of breakdowns.
 */
return new class extends Migration
{
    private const LOCKED = ['pos_tickets', 'pos_closures'];

    public function up(): void
    {
        Schema::table('company_profiles', function (Blueprint $table) {
            $table->boolean('pos_onsite')->default(false);
            $table->string('pos_onsite_category', 20)->nullable();
            $table->string('pos_register_id', 60)->nullable();
            $table->string('pos_imdf', 60)->nullable();
        });

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->foreignId('refund_of_id')->nullable()->constrained('pos_orders')->restrictOnDelete();
            $table->string('refund_reason', 200)->nullable();
        });
        Schema::table('pos_order_lines', function (Blueprint $table) {
            $table->foreignId('refund_of_line_id')->nullable()->constrained('pos_order_lines')->restrictOnDelete();
        });

        Schema::create('pos_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seq')->unique();
            $table->string('operation', 10);   // sale | refund | training
            $table->string('kind', 10);        // normal | copy | proforma
            $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->restrictOnDelete();
            $table->foreignId('original_id')->nullable()->constrained('pos_tickets')->restrictOnDelete();
            $table->foreignId('session_id')->nullable()->constrained('pos_sessions')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('issued_at')->index();
            $table->decimal('total', 15, 3);
            $table->text('payload');           // the exact text that is hashed
            $table->string('prev_hash', 64);
            $table->string('hash', 64);
        });

        Schema::create('pos_ticket_prints', function (Blueprint $table) {
            $table->foreignId('ticket_id')->primary()->constrained('pos_tickets')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('printed_at');
        });

        Schema::create('pos_closures', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seq')->unique();
            $table->date('business_date')->index();
            $table->unsignedBigInteger('first_ticket');
            $table->unsignedBigInteger('last_ticket');
            $table->decimal('total', 15, 3);
            $table->text('payload');
            $table->string('prev_hash', 64);
            $table->string('hash', 64);
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();   // null: closed by the scheduler
            $table->dateTime('closed_at');
        });

        Schema::create('pos_incidents', function (Blueprint $table) {
            $table->id();
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('declared_at')->nullable();
            $table->string('description', 500);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // The database itself refuses to change or delete a ticket or a closing.
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("CREATE OR REPLACE FUNCTION pos_journal_locked() RETURNS trigger AS \$\$
                BEGIN RAISE EXCEPTION 'The cash register journal cannot be changed'; END; \$\$ LANGUAGE plpgsql");
        }
        foreach (self::LOCKED as $t) {
            if (DB::getDriverName() === 'pgsql') {
                DB::unprepared("CREATE TRIGGER {$t}_locked BEFORE UPDATE OR DELETE ON {$t} FOR EACH ROW EXECUTE FUNCTION pos_journal_locked()");
            } else {
                foreach (['UPDATE', 'DELETE'] as $op) {
                    DB::unprepared("CREATE TRIGGER {$t}_no_{$op} BEFORE {$op} ON {$t} BEGIN SELECT RAISE(ABORT, 'The cash register journal cannot be changed'); END");
                }
            }
        }
    }

    public function down(): void
    {
        foreach (['pos_incidents', 'pos_closures', 'pos_ticket_prints', 'pos_tickets'] as $t) {
            Schema::dropIfExists($t);
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS pos_journal_locked()');
        }
        Schema::table('pos_order_lines', fn (Blueprint $table) => $table->dropConstrainedForeignId('refund_of_line_id'));
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('refund_of_id');
            $table->dropColumn('refund_reason');
        });
        Schema::table('company_profiles', fn (Blueprint $table) => $table->dropColumn(['pos_onsite', 'pos_onsite_category', 'pos_register_id', 'pos_imdf']));
    }
};

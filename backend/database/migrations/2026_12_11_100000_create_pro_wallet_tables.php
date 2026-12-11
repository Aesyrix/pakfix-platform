<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The professional's commission wallet.
 *
 * Customers pay professionals in cash, so PakFix's commission is owed by the
 * professional: every confirmed job adds its commission to their balance,
 * and they pay it to PakFix's JazzCash account. They report each payment
 * (screenshot, transaction ID, their payment ID); PakFix checks it against
 * the JazzCash statement and clears it. Past the limit, no new jobs until
 * they pay. Nothing is paid in advance: PakFix never holds a pro's money.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_payments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('reference', 32)->unique();
            $table->foreignId('technician_profile_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->string('transaction_id', 64);
            $table->string('screenshot_disk', 16);
            $table->string('screenshot_path');
            // pending | approved | rejected
            $table->string('status', 12)->default('pending')->index();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['technician_profile_id', 'status']);
            $table->index('transaction_id');
        });

        Schema::create('pro_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('technician_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('commission_payment_id')->nullable()->constrained()->nullOnDelete();
            // commission (owed) | payment (paid) | reversal (job refunded) | adjustment (by PakFix)
            $table->string('type', 16);
            // Positive: the pro owes it. Negative: paid or taken off.
            $table->bigInteger('amount_minor');
            $table->decimal('rate', 5, 2)->nullable();
            $table->unsignedBigInteger('job_total_minor')->nullable();
            $table->string('note')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['technician_profile_id', 'created_at']);
            // One commission and at most one reversal per job.
            $table->unique(['booking_id', 'type']);
        });

        Schema::table('technician_profiles', function (Blueprint $table): void {
            // The payment ID a pro writes in the JazzCash note, e.g. PFP-000012.
            $table->string('payment_code', 16)->nullable()->unique()->after('slug');
        });

        $defaults = [
            ['wallet.commission_percent', '25', 'Commission (%)'],
            ['wallet.block_limit', '1000', 'Stop new jobs when commission owed reaches (Rs)'],
            ['wallet.account_title', 'MUHAMMAD Shop', 'JazzCash account title'],
            ['wallet.account_number', '01365912392', 'JazzCash account number'],
            ['wallet.till_id', '9850080059', 'JazzCash till ID'],
            ['wallet.qr_path', null, 'Payment QR image'],
        ];
        foreach ($defaults as [$key, $value, $label]) {
            if (! DB::table('settings')->where('key', $key)->exists()) {
                DB::table('settings')->insert([
                    'key' => $key,
                    'group' => 'wallet',
                    'value' => $value,
                    'type' => 'string',
                    'label' => $label,
                    'is_secret' => false,
                    'is_public' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('technician_profiles', function (Blueprint $table): void {
            $table->dropUnique(['payment_code']);
            $table->dropColumn('payment_code');
        });
        Schema::dropIfExists('pro_ledger_entries');
        Schema::dropIfExists('commission_payments');
        DB::table('settings')->where('group', 'wallet')->delete();
    }
};

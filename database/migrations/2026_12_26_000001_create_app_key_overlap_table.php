<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Replaced API keys that go on working for a while beside the new key of their app, as SHA-256 digests, and until when
 * an old key of an app works (app.old_key_until, UTC). app_id has no foreign key, as every foreign key to app becomes a
 * relation in system/app.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('app_key_overlap')) {
            Schema::create('app_key_overlap', function (Blueprint $t) {
                $t->increments('id');
                $t->integer('app_id')->unsigned()->index();
                $t->char('digest', 64)->unique();
                $t->dateTime('replaced_at');
                $t->dateTime('ends_at');
                $t->dateTime('last_call_at')->nullable();
                $t->string('last_call_from', 45)->nullable();
                $t->dateTime('new_key_first_call_at')->nullable();
            });
        }

        if (!Schema::hasIndex('app_key_overlap', ['digest'], 'unique')) {
            Schema::table('app_key_overlap', fn (Blueprint $t) => $t->unique('digest'));
        }

        if (!Schema::hasColumn('app', 'old_key_until')) {
            Schema::table('app', function (Blueprint $t) {
                $t->dateTime('old_key_until')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('app', 'old_key_until')) {
            Schema::table('app', function (Blueprint $t) {
                $t->dropColumn('old_key_until');
            });
        }
        Schema::dropIfExists('app_key_overlap');
    }
};

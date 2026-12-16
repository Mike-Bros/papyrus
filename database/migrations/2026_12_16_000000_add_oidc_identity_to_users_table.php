<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The OpenID Connect identity an account signs in with, if any.
     *
     * An OIDC provider names a person by the pair of its issuer and a subject that is unique within
     * that issuer. The email address is not stable (people change it, and providers let them), so
     * the pair is what a returning sign-in is matched on. The unique index makes one provider
     * identity map to one account at most. Both columns are null on an account that has never
     * signed in this way, and SQLite and every other driver Laravel supports treat nulls as
     * distinct under a unique index.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('oidc_issuer')->nullable()->after('tour_completed_at');
            $table->string('oidc_subject')->nullable()->after('oidc_issuer');
            $table->unique(['oidc_issuer', 'oidc_subject']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['oidc_issuer', 'oidc_subject']);
            $table->dropColumn(['oidc_issuer', 'oidc_subject']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('account_activation_tokens');
    }

    public function down(): void
    {
        if (! Schema::hasTable('account_activation_tokens')) {
            Schema::create('account_activation_tokens', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('token_hash', 64)->unique('idx_act_token_hash')->comment('SHA-256 hash of raw activation token');
                $table->timestamp('expires_at')->comment('72-hour expiration timestamp');
                $table->timestamp('used_at')->nullable()->comment('Timestamp when token was redeemed');
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('user_id', 'fk_activation_tokens_user')
                    ->references('id')->on('users')
                    ->onDelete('cascade');

                $table->index(['user_id', 'expires_at'], 'idx_act_user_expires');
            });
        }
    }
};

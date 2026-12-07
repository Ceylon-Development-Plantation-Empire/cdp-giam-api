<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Create credential_registry table with single database-enforced unique index on identifier_normalized (FIX 1)
        Schema::create('credential_registry', function (Blueprint $table) {
            $table->id();
            $table->string('identifier_normalized', 191)->comment('Lowercase, trimmed canonical identifier');
            $table->string('credential_type', 32)->comment('Credential type, e.g. username, email, both');
            $table->boolean('is_username')->default(false)->comment('Flag: identifier active as username');
            $table->boolean('is_email')->default(false)->comment('Flag: identifier active as email');
            $table->string('principal_type', 32)->comment('Principal model type, e.g. employee');
            $table->string('principal_id', 64)->comment('Principal ID (stringified int or uuid)');
            $table->timestamp('reserved_at')->useCurrent()->comment('Timestamp of reservation');

            $table->unique('identifier_normalized', 'cred_reg_identifier_unique');
            $table->index(['principal_type', 'principal_id'], 'cred_reg_principal_idx');
        });

        // 2. Install MySQL Triggers on credential_registry table (Ownership Transfer Protection)
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            DB::unprepared("DROP TRIGGER IF EXISTS trg_credential_registry_bu");
            DB::unprepared("
                CREATE TRIGGER trg_credential_registry_bu
                BEFORE UPDATE ON credential_registry
                FOR EACH ROW
                BEGIN
                    -- Tombstones are permanent and immutable (Safeguard 1)
                    IF BINARY OLD.principal_type = 'tombstone' THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Tombstone record is immutable and cannot be transferred or reassigned.';
                    END IF;

                    -- Historical ownership must never be transferred to another principal, unless transitioning to tombstone (Safeguard 1)
                    IF (BINARY OLD.principal_id != BINARY NEW.principal_id OR BINARY OLD.principal_type != BINARY NEW.principal_type)
                       AND NEW.principal_type != 'tombstone' THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Ownership transfer prohibited: Credential reservation cannot be transferred to another principal.';
                    END IF;
                END
            ");

            // 3. Install MySQL Triggers on users table (Single Authoritative Writer Pattern)
            // After Insert Trigger
            DB::unprepared("DROP TRIGGER IF EXISTS trg_users_credential_registry_ai");
            DB::unprepared("
                CREATE TRIGGER trg_users_credential_registry_ai
                AFTER INSERT ON users
                FOR EACH ROW
                BEGIN
                    IF NEW.username IS NOT NULL AND TRIM(NEW.username) != '' AND NEW.email IS NOT NULL AND TRIM(NEW.email) != '' AND LOWER(TRIM(NEW.username)) = LOWER(TRIM(NEW.email)) THEN
                        INSERT INTO credential_registry (identifier_normalized, credential_type, is_username, is_email, principal_type, principal_id, reserved_at)
                        VALUES (LOWER(TRIM(NEW.username)), 'both', 1, 1, 'employee', CAST(NEW.id AS CHAR), CURRENT_TIMESTAMP);
                    ELSE
                        IF NEW.username IS NOT NULL AND TRIM(NEW.username) != '' THEN
                            INSERT INTO credential_registry (identifier_normalized, credential_type, is_username, is_email, principal_type, principal_id, reserved_at)
                            VALUES (LOWER(TRIM(NEW.username)), 'username', 1, 0, 'employee', CAST(NEW.id AS CHAR), CURRENT_TIMESTAMP);
                        END IF;

                        IF NEW.email IS NOT NULL AND TRIM(NEW.email) != '' THEN
                            INSERT INTO credential_registry (identifier_normalized, credential_type, is_username, is_email, principal_type, principal_id, reserved_at)
                            VALUES (LOWER(TRIM(NEW.email)), 'email', 0, 1, 'employee', CAST(NEW.id AS CHAR), CURRENT_TIMESTAMP);
                        END IF;
                    END IF;
                END
            ");

            // After Update Trigger
            DB::unprepared("DROP TRIGGER IF EXISTS trg_users_credential_registry_au");
            DB::unprepared("
                CREATE TRIGGER trg_users_credential_registry_au
                AFTER UPDATE ON users
                FOR EACH ROW
                BEGIN
                    -- Handle username update
                    IF (OLD.username IS NULL AND NEW.username IS NOT NULL) OR
                       (OLD.username IS NOT NULL AND NEW.username IS NOT NULL AND LOWER(TRIM(OLD.username)) != LOWER(TRIM(NEW.username))) THEN
                        
                        -- Release old username if present
                        IF OLD.username IS NOT NULL AND TRIM(OLD.username) != '' THEN
                            IF OLD.email IS NOT NULL AND LOWER(TRIM(OLD.username)) = LOWER(TRIM(OLD.email)) THEN
                                UPDATE credential_registry
                                SET is_username = 0, credential_type = 'email', reserved_at = CURRENT_TIMESTAMP
                                WHERE identifier_normalized = LOWER(TRIM(OLD.username)) AND principal_type = 'employee' AND BINARY principal_id = BINARY CAST(OLD.id AS CHAR);
                            ELSE
                                DELETE FROM credential_registry
                                WHERE identifier_normalized = LOWER(TRIM(OLD.username)) AND principal_type = 'employee' AND BINARY principal_id = BINARY CAST(OLD.id AS CHAR);
                            END IF;
                        END IF;

                        -- Reserve new username
                        IF NEW.username IS NOT NULL AND TRIM(NEW.username) != '' THEN
                            IF NEW.email IS NOT NULL AND LOWER(TRIM(NEW.username)) = LOWER(TRIM(NEW.email)) AND
                               EXISTS (SELECT 1 FROM credential_registry WHERE identifier_normalized = LOWER(TRIM(NEW.username)) AND principal_type = 'employee' AND BINARY principal_id = BINARY CAST(OLD.id AS CHAR)) THEN
                                UPDATE credential_registry
                                SET is_username = 1, credential_type = 'both', reserved_at = CURRENT_TIMESTAMP
                                WHERE identifier_normalized = LOWER(TRIM(NEW.username)) AND principal_type = 'employee' AND BINARY principal_id = BINARY CAST(OLD.id AS CHAR);
                            ELSE
                                INSERT INTO credential_registry (identifier_normalized, credential_type, is_username, is_email, principal_type, principal_id, reserved_at)
                                VALUES (LOWER(TRIM(NEW.username)), 'username', 1, 0, 'employee', CAST(OLD.id AS CHAR), CURRENT_TIMESTAMP);
                            END IF;
                        END IF;
                    END IF;

                    -- Handle email update
                    IF (OLD.email IS NULL AND NEW.email IS NOT NULL) OR
                       (OLD.email IS NOT NULL AND NEW.email IS NOT NULL AND LOWER(TRIM(OLD.email)) != LOWER(TRIM(NEW.email))) THEN
                        
                        -- Release old email if present
                        IF OLD.email IS NOT NULL AND TRIM(OLD.email) != '' THEN
                            IF OLD.username IS NOT NULL AND LOWER(TRIM(OLD.email)) = LOWER(TRIM(OLD.username)) THEN
                                UPDATE credential_registry
                                SET is_email = 0, credential_type = 'username', reserved_at = CURRENT_TIMESTAMP
                                WHERE identifier_normalized = LOWER(TRIM(OLD.email)) AND principal_type = 'employee' AND BINARY principal_id = BINARY CAST(OLD.id AS CHAR);
                            ELSE
                                DELETE FROM credential_registry
                                WHERE identifier_normalized = LOWER(TRIM(OLD.email)) AND principal_type = 'employee' AND BINARY principal_id = BINARY CAST(OLD.id AS CHAR);
                            END IF;
                        END IF;

                        -- Reserve new email
                        IF NEW.email IS NOT NULL AND TRIM(NEW.email) != '' THEN
                            IF NEW.username IS NOT NULL AND LOWER(TRIM(NEW.email)) = LOWER(TRIM(NEW.username)) AND
                               EXISTS (SELECT 1 FROM credential_registry WHERE identifier_normalized = LOWER(TRIM(NEW.email)) AND principal_type = 'employee' AND BINARY principal_id = BINARY CAST(OLD.id AS CHAR)) THEN
                                UPDATE credential_registry
                                SET is_email = 1, credential_type = 'both', reserved_at = CURRENT_TIMESTAMP
                                WHERE identifier_normalized = LOWER(TRIM(NEW.email)) AND principal_type = 'employee' AND BINARY principal_id = BINARY CAST(OLD.id AS CHAR);
                            ELSE
                                INSERT INTO credential_registry (identifier_normalized, credential_type, is_username, is_email, principal_type, principal_id, reserved_at)
                                VALUES (LOWER(TRIM(NEW.email)), 'email', 0, 1, 'employee', CAST(OLD.id AS CHAR), CURRENT_TIMESTAMP);
                            END IF;
                        END IF;
                    END IF;
                END
            ");

            // After Delete Trigger (Hard delete cleanup only; soft deletion retains credentials - FIX 2)
            DB::unprepared("DROP TRIGGER IF EXISTS trg_users_credential_registry_ad");
            DB::unprepared("
                CREATE TRIGGER trg_users_credential_registry_ad
                AFTER DELETE ON users
                FOR EACH ROW
                BEGIN
                    DELETE FROM credential_registry
                    WHERE principal_type = 'employee' AND BINARY principal_id = BINARY CAST(OLD.id AS CHAR);
                END
            ");
        }

        // 4. Historical Backfill using Set-Difference
        if (Schema::hasTable('users')) {
            // Backfill username == email first
            DB::affectingStatement("
                INSERT INTO credential_registry (identifier_normalized, credential_type, is_username, is_email, principal_type, principal_id, reserved_at)
                SELECT LOWER(TRIM(u.username)), 'both', 1, 1, 'employee', CAST(u.id AS CHAR), CURRENT_TIMESTAMP
                FROM users u
                LEFT JOIN credential_registry cr ON cr.identifier_normalized = LOWER(TRIM(u.username))
                WHERE cr.id IS NULL 
                  AND u.username IS NOT NULL AND TRIM(u.username) != ''
                  AND u.email IS NOT NULL AND LOWER(TRIM(u.username)) = LOWER(TRIM(u.email))
            ");

            // Backfill usernames
            DB::affectingStatement("
                INSERT INTO credential_registry (identifier_normalized, credential_type, is_username, is_email, principal_type, principal_id, reserved_at)
                SELECT LOWER(TRIM(u.username)), 'username', 1, 0, 'employee', CAST(u.id AS CHAR), CURRENT_TIMESTAMP
                FROM users u
                LEFT JOIN credential_registry cr ON cr.identifier_normalized = LOWER(TRIM(u.username))
                WHERE cr.id IS NULL AND u.username IS NOT NULL AND TRIM(u.username) != ''
            ");

            // Backfill emails
            DB::affectingStatement("
                INSERT INTO credential_registry (identifier_normalized, credential_type, is_username, is_email, principal_type, principal_id, reserved_at)
                SELECT LOWER(TRIM(u.email)), 'email', 0, 1, 'employee', CAST(u.id AS CHAR), CURRENT_TIMESTAMP
                FROM users u
                LEFT JOIN credential_registry cr ON cr.identifier_normalized = LOWER(TRIM(u.email))
                WHERE cr.id IS NULL AND u.email IS NOT NULL AND TRIM(u.email) != ''
            ");
        }
    }

    /**
     * Reverse the migrations.
     * Implements Safe Production Rollback Guard (FIX 3):
     * Does NOT drop tables in persistent environments; drops are permitted ONLY during testing teardown.
     */
    public function down(): void
    {
        // Production Safe Rollback Guard (Safeguard 2):
        // In persistent production/staging environments, synchronization triggers and tables MUST remain
        // active during application rollback to protect against credential collisions and unmapped writes.
        // Drops are permitted ONLY during automated test teardown.
        if (app()->environment('testing')) {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'mysql') {
                DB::unprepared("DROP TRIGGER IF EXISTS trg_credential_registry_bu");
                DB::unprepared("DROP TRIGGER IF EXISTS trg_users_credential_registry_ai");
                DB::unprepared("DROP TRIGGER IF EXISTS trg_users_credential_registry_au");
                DB::unprepared("DROP TRIGGER IF EXISTS trg_users_credential_registry_ad");
            }

            Schema::dropIfExists('credential_registry');
        }
    }
};

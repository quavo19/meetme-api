<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        $column = DB::selectOne("SELECT data_type FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'users' AND column_name = 'id'");
        if ($column?->data_type === 'uuid') {
            return;
        }
        DB::statement('ALTER TABLE users ADD COLUMN migration_uuid uuid NOT NULL DEFAULT gen_random_uuid()');
        DB::statement('ALTER TABLE sessions ADD COLUMN migration_uuid uuid');
        DB::statement('UPDATE sessions SET migration_uuid = users.migration_uuid FROM users WHERE sessions.user_id = users.id');
        DB::statement('ALTER TABLE sessions ALTER COLUMN user_id TYPE uuid USING migration_uuid');
        DB::statement('ALTER TABLE sessions DROP COLUMN migration_uuid');
        DB::statement('ALTER TABLE personal_access_tokens ADD COLUMN migration_uuid uuid');
        DB::statement('UPDATE personal_access_tokens SET migration_uuid = users.migration_uuid FROM users WHERE personal_access_tokens.tokenable_id = users.id');
        DB::statement('ALTER TABLE personal_access_tokens ALTER COLUMN tokenable_id TYPE uuid USING migration_uuid');
        DB::statement('ALTER TABLE personal_access_tokens DROP COLUMN migration_uuid');
        DB::statement('ALTER TABLE users ALTER COLUMN id DROP DEFAULT');
        DB::statement('ALTER TABLE users ALTER COLUMN id TYPE uuid USING migration_uuid');
        DB::statement('ALTER TABLE users DROP COLUMN migration_uuid');
    }

    public function down(): void
    {
        // UUID identities are retained when rolling back meeting features.
    }
};

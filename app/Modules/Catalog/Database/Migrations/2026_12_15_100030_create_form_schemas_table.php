<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versioned dynamic forms (spec § 2.1). One row per (schema_key, version);
 * at most one draft and one published row per key.
 *
 * Published and archived rows are immutable (design § 6.2). On PostgreSQL a
 * trigger enforces it: such a row may only move published → archived (and
 * touch updated_at); it can never be deleted. The FormSchema model enforces
 * the same rule for other drivers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_schemas', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('schema_key', 64);
            $table->unsignedInteger('version');
            $table->string('status', 16);
            $table->string('title', 200)->nullable();
            $table->jsonb('fields');
            $table->timestamp('published_at')->nullable();
            // No FK: an ON DELETE action would have to rewrite an immutable row.
            // The name is copied so the record stays readable.
            $table->ulid('published_by_id')->nullable();
            $table->string('published_by_name', 160)->nullable();
            $table->timestamps();

            $table->unique(['schema_key', 'version']);
            $table->index(['schema_key', 'status']);
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("ALTER TABLE form_schemas ADD CONSTRAINT form_schemas_status_check CHECK (status IN ('draft', 'published', 'archived'))");
        DB::statement("CREATE UNIQUE INDEX form_schemas_one_draft ON form_schemas (schema_key) WHERE status = 'draft'");
        DB::statement("CREATE UNIQUE INDEX form_schemas_one_published ON form_schemas (schema_key) WHERE status = 'published'");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION form_schemas_guard_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status <> 'draft' THEN
                        RAISE EXCEPTION 'form_schemas % v% is %, and cannot be deleted', OLD.schema_key, OLD.version, OLD.status
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF OLD.status <> 'draft' THEN
                    IF NEW.id IS DISTINCT FROM OLD.id
                        OR NEW.schema_key IS DISTINCT FROM OLD.schema_key
                        OR NEW.version IS DISTINCT FROM OLD.version
                        OR NEW.title IS DISTINCT FROM OLD.title
                        OR NEW.fields IS DISTINCT FROM OLD.fields
                        OR NEW.published_at IS DISTINCT FROM OLD.published_at
                        OR NEW.published_by_id IS DISTINCT FROM OLD.published_by_id
                        OR NEW.published_by_name IS DISTINCT FROM OLD.published_by_name
                        OR NEW.created_at IS DISTINCT FROM OLD.created_at
                    THEN
                        RAISE EXCEPTION 'form_schemas % v% is %, and its content cannot change', OLD.schema_key, OLD.version, OLD.status
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF NEW.status IS DISTINCT FROM OLD.status
                        AND NOT (OLD.status = 'published' AND NEW.status = 'archived')
                    THEN
                        RAISE EXCEPTION 'form_schemas % v% cannot move from % to %', OLD.schema_key, OLD.version, OLD.status, NEW.status
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            SQL);

        DB::unprepared('CREATE TRIGGER form_schemas_immutable BEFORE UPDATE OR DELETE ON form_schemas FOR EACH ROW EXECUTE FUNCTION form_schemas_guard_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('form_schemas');

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS form_schemas_guard_immutable()');
        }
    }
};

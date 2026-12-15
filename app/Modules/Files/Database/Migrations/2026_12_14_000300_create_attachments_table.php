<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Uploaded files in the private bucket (design § 6.6, § 8). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            // Uploader. Nullable for public partner-registration uploads.
            $table->nullableUlidMorphs('owner');
            $table->string('uploaded_by_label', 160)->nullable();
            $table->string('purpose', 48)->index();
            $table->string('visibility', 16);
            $table->string('disk', 32);
            $table->string('path', 255)->unique();
            $table->string('original_name', 255);
            $table->string('mime_type', 127);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            // ClamAV scanning arrives later; until then files are `not_scanned`.
            $table->string('scan_status', 16)->default('not_scanned');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};

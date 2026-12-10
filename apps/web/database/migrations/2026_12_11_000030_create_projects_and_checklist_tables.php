<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PJ-001 / PJ-002 — Project Studio.
 *
 * Two tables that exist only to keep a launch plan honest: a project is a row a human edits, and its launch
 * checklist is a list of items whose state a human changes. Nothing here deploys a token, signs a transaction or
 * talks to a chain — the studio is a notebook, not a launcher (AGENTS.md S-2). Readiness is therefore *derived*
 * from the checklist rather than stored: a number someone can type is not evidence that a launch is ready.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('key', 96)->unique();          // stable handle used in URLs and audit rows
            $t->string('name', 200);
            $t->string('stage', 24)->default('research'); // research|content|community|launch_ready
            $t->string('owner', 96)->nullable();
            $t->text('notes')->nullable();
            $t->timestampsTz();
        });

        Schema::create('project_checklist_items', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $t->string('item_key', 96);               // narrative, tokenomics, legal, content
            $t->string('title', 200);
            $t->text('body')->nullable();
            $t->string('state', 12)->default('todo'); // todo|doing|done
            $t->string('severity', 8)->default('info'); // info|warn|bad — how much a missing item blocks a launch
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestampTz('done_at', 6)->nullable();
            $t->timestampsTz();
            $t->unique(['project_id', 'item_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_checklist_items');
        Schema::dropIfExists('projects');
    }
};

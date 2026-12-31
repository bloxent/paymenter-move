<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ext_bxmove_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 20);
            $table->text('access')->nullable();
            $table->json('choices');
            $table->string('state', 20)->default('new');
            $table->string('kind', 20)->nullable();
            $table->unsignedBigInteger('position')->default(0);
            $table->json('counts')->nullable();
            $table->string('said', 500)->nullable();
            $table->timestamp('moved_at')->nullable();
            $table->timestamps();
        });
        Schema::create('ext_bxmove_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('ext_bxmove_runs')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('old', 100);
            $table->string('new', 20)->nullable();
            $table->boolean('made')->default(false);
            $table->char('seen', 32)->nullable();
            $table->string('mark', 100)->nullable();
            $table->unique(['run_id', 'kind', 'old']);
            $table->index(['kind', 'new']);
            $table->index(['run_id', 'kind', 'mark']);
        });
        Schema::create('ext_bxmove_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('ext_bxmove_runs')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('old', 100);
            $table->string('weight', 10);
            $table->string('text', 300);
            $table->index(['run_id', 'weight']);
        });
    }

    public function down(): void
    {
        foreach (['notes', 'links', 'runs'] as $one) {
            Schema::dropIfExists("ext_bxmove_$one");
        }
    }
};

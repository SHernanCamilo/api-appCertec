<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('report_definitions')) {
            Schema::create('report_definitions', function (Blueprint $table) {
                $table->id();
                $table->string('name', 255);
                $table->string('category', 100);
                $table->json('page_setup')->nullable();
                $table->json('layout_json')->nullable();
                $table->json('parameters_json')->nullable();
                $table->json('queries_json')->nullable();
                $table->unsignedBigInteger('created_by');
                $table->timestamps();
                $table->softDeletes();

                $table->index('category');
                $table->index('created_by');
                $table->index('deleted_at');
                $table->foreign('created_by')->references('id')->on('users')->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('report_definitions');
    }
};

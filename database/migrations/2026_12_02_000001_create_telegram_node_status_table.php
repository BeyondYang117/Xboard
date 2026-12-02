<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_telegram_node_status', function (Blueprint $table) {
            $table->string('destination')->primary();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->boolean('pinned')->default(false);
            $table->longText('reported_failures')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_telegram_node_status');
    }
};

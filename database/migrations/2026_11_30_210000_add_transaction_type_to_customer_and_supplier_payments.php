<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['customer_payments', 'supplier_payments'] as $tableName) {
            if (! Schema::hasColumn($tableName, 'transaction_type')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->string('transaction_type', 20)->default('payment')->after('currency');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['customer_payments', 'supplier_payments'] as $tableName) {
            if (Schema::hasColumn($tableName, 'transaction_type')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('transaction_type');
                });
            }
        }
    }
};

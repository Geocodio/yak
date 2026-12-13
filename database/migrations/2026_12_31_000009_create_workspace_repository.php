<?php

use App\Models\Repository;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('repositories') && Schema::hasColumn('repositories', 'is_workspace')) {
            Repository::workspace()->forceFill(['is_workspace' => true])->save();
        }
    }
};

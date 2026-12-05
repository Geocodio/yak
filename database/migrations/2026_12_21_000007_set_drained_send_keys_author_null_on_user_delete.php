<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A deleted user's rows stay with their stored name and source, so the co-owner check still counts the sender.
     * Dropping and adding the foreign key are separate statements, so each step checks the current state first and
     * a run that stopped halfway can run again.
     */
    public function up(): void
    {
        $this->replaceForeignKey('set null');
    }

    public function down(): void
    {
        $this->replaceForeignKey('cascade');
    }

    private function replaceForeignKey(string $deleteRule): void
    {
        if ($this->deleteRule() === $deleteRule) {
            return;
        }

        if ($this->deleteRule() !== null) {
            Schema::table('drained_send_keys', function (Blueprint $table) {
                $table->dropForeign(['author_user_id']);
            });
        }

        Schema::table('drained_send_keys', function (Blueprint $table) use ($deleteRule) {
            $foreignKey = $table->foreign('author_user_id')->references('id')->on('users');
            $deleteRule === 'cascade' ? $foreignKey->cascadeOnDelete() : $foreignKey->nullOnDelete();
        });
    }

    /**
     * The delete rule of the foreign key on `author_user_id`, or null when there is none.
     */
    private function deleteRule(): ?string
    {
        $foreignKey = collect(Schema::getForeignKeys('drained_send_keys'))->first(fn (array $key): bool => $key['columns'] === ['author_user_id']);

        return $foreignKey === null ? null : strtolower((string) $foreignKey['on_delete']);
    }
};

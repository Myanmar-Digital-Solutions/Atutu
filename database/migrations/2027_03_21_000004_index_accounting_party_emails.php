<?php

use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Shared\Support\EncryptedValue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A contact's email address is written on invoices, so it is encrypted at rest —
 * which also means no query can ask for it.
 *
 * The help portal has to, though: a customer who writes twice is one person, and
 * the single contact book the suite shares must not gain a second row for the
 * same address. So the address gets the same treatment a login does, following
 * `2026_11_04_000015_encrypt_user_pii`: a deterministic blind index beside the
 * ciphertext, which finds candidates without ever storing the plaintext.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_parties')) {
            return;
        }

        if (! Schema::connection('business')->hasColumn('accounting_parties', 'email_index')) {
            Schema::connection('business')->table('accounting_parties', function (Blueprint $table): void {
                $table->string('email_index', 64)->nullable()->after('email');
            });
        }

        $this->indexExistingRows();

        Schema::connection('business')->table('accounting_parties', function (Blueprint $table): void {
            $table->index(['workspace_id', 'email_index'], 'accounting_parties_workspace_email_index_index');
        });
    }

    public function down(): void
    {
        if (! Schema::connection('business')->hasTable('accounting_parties')) {
            return;
        }

        Schema::connection('business')->table('accounting_parties', function (Blueprint $table): void {
            $table->dropIndex('accounting_parties_workspace_email_index_index');
        });

        if (Schema::connection('business')->hasColumn('accounting_parties', 'email_index')) {
            Schema::connection('business')->table('accounting_parties', function (Blueprint $table): void {
                $table->dropColumn('email_index');
            });
        }
    }

    /**
     * Rows written before this column existed are filled in here, so an old
     * contact is found by a portal form exactly as a new one is.
     */
    private function indexExistingRows(): void
    {
        DB::connection('business')->table('accounting_parties')->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                if ($row->email_index !== null) {
                    continue;
                }

                $index = BlindIndex::email(EncryptedValue::decrypt($row->email));

                if ($index === null) {
                    continue;
                }

                DB::connection('business')->table('accounting_parties')->where('id', $row->id)->update(['email_index' => $index]);
            }
        });
    }
};

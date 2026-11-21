<?php

use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Shared\Support\EncryptedValue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $encryptedColumns = [
        'name',
        'phone',
        'username',
        'email',
        'about',
        'date_of_birth',
        'gender',
        'location',
        'website',
    ];

    public function up(): void
    {
        $this->dropUniqueIndexes(['phone', 'username', 'email']);

        Schema::table('users', function (Blueprint $table): void {
            $table->text('name')->nullable()->change();
            $table->text('phone')->change();
            $table->text('username')->nullable()->change();
            $table->text('email')->nullable()->change();
            $table->text('about')->nullable()->change();
            $table->text('date_of_birth')->nullable()->change();
            $table->text('gender')->nullable()->change();
            $table->text('location')->nullable()->change();
            $table->text('website')->nullable()->change();

            $table->string('phone_index', 64)->nullable();
            $table->string('username_index', 64)->nullable();
            $table->string('email_index', 64)->nullable();
            $table->string('name_index', 64)->nullable();
        });

        $this->encryptExistingRows();

        Schema::table('users', function (Blueprint $table): void {
            $table->unique('phone_index');
            $table->unique('username_index');
            $table->unique('email_index');
            $table->index('name_index');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['phone_index']);
            $table->dropUnique(['username_index']);
            $table->dropUnique(['email_index']);
            $table->dropIndex(['name_index']);
        });

        $this->decryptExistingRows();

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['phone_index', 'username_index', 'email_index', 'name_index']);

            $table->string('name')->nullable()->change();
            $table->string('phone', 20)->change();
            $table->string('username', 30)->nullable()->change();
            $table->string('email')->nullable()->change();
            $table->string('about', 160)->nullable()->change();
            $table->date('date_of_birth')->nullable()->change();
            $table->string('gender', 20)->nullable()->change();
            $table->string('location', 100)->nullable()->change();
            $table->string('website')->nullable()->change();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->unique('phone');
            $table->unique('username');
            $table->unique('email');
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function dropUniqueIndexes(array $columns): void
    {
        foreach ($columns as $column) {
            try {
                Schema::table('users', fn (Blueprint $table) => $table->dropUnique([$column]));
            } catch (Throwable) {
                // Index is already gone (for example on a partially migrated database).
            }
        }
    }

    private function encryptExistingRows(): void
    {
        DB::table('users')->orderBy('id')->chunkById(100, function ($users): void {
            foreach ($users as $user) {
                $update = [];

                foreach ($this->encryptedColumns as $column) {
                    $update[$column] = EncryptedValue::encrypt(
                        EncryptedValue::decrypt($user->{$column}),
                    );
                }

                $update['phone_index'] = BlindIndex::phone(EncryptedValue::decrypt($user->phone));
                $update['username_index'] = BlindIndex::username(EncryptedValue::decrypt($user->username));
                $update['email_index'] = BlindIndex::email(EncryptedValue::decrypt($user->email));
                $update['name_index'] = BlindIndex::name(EncryptedValue::decrypt($user->name));

                DB::table('users')->where('id', $user->id)->update($update);
            }
        });
    }

    private function decryptExistingRows(): void
    {
        DB::table('users')->orderBy('id')->chunkById(100, function ($users): void {
            foreach ($users as $user) {
                $update = [];

                foreach ($this->encryptedColumns as $column) {
                    $update[$column] = EncryptedValue::decrypt($user->{$column});
                }

                DB::table('users')->where('id', $user->id)->update($update);
            }
        });
    }
};

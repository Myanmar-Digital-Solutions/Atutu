<?php

namespace App\Modules\MiniApps\Console\Commands;

use App\Modules\MiniApps\Support\Bundle\BundleSigner;
use Illuminate\Console\Command;

/**
 * Mints the keypair that signs mini app bundles.
 *
 * The split matters more here than anywhere else in the platform: the private seed belongs
 * to whoever publishes, and the public half belongs to the app binary. A deployment that
 * keeps both can quietly sign a bundle and hand its members a build that trusts it, so the
 * seed lives in exactly one place and the app is rebuilt whenever that place changes.
 */
class GenerateBundleKeys extends Command
{
    protected $signature = 'mini-app:keys {--write= : Also save the seed to this path and leave it unreadable to others}';

    protected $description = 'Generate an Ed25519 bundle signing seed and the public key to pin in the app';

    public function handle(): int
    {
        $pair = BundleSigner::generate();

        $target = $this->option('write');

        if ($target !== null && $target !== '') {
            file_put_contents((string) $target, $pair['seed']);
            @chmod((string) $target, 0600);

            $this->info("Seed written to {$target}. Reference it with ATUTU_BUNDLE_SIGNING_SEED=@{$target} so it never sits in an environment dump.");
        } else {
            $this->line('ATUTU_BUNDLE_SIGNING_SEED='.$pair['seed']);
        }

        $this->newLine();
        $this->line('Pinning half — goes in the app and in ATUTU_BUNDLE_VERIFY_KEY:');
        $this->line('ATUTU_BUNDLE_VERIFY_KEY='.$pair['public_key']);
        $this->line('key id: '.$pair['key_id']);

        return self::SUCCESS;
    }
}

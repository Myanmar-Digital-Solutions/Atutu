<?php

namespace App\Modules\Contacts\Support\Manifests;

use App\Modules\Contacts\Models\Contact;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Device contacts matched to people already on Atutu.
 *
 * Nested by design: the mobile app shell carries Contacts as a bottom-navigation tab
 * (`app_shell.dart`), and call and chat threads open it from their own header. It is
 * deliberately not a launcher tile because the web shell has no contacts screen.
 */
final class ContactsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'contacts';

    protected string $name = 'Contacts';

    protected string $description = 'Device contacts matched to people on Atutu.';

    protected string $icon = 'users';

    protected string $color = '#3390EC';

    protected int $position = 67;

    protected string $module = 'Contacts';

    protected bool $tile = false;

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'contacts', label: 'Contacts'),
            'contact' => MiniAppLink::make('contact', 'contact', ['contact_id'], label: 'Contact'),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['contact.contact'];
    }

    /**
     * @return list<string>
     */
    public function relatedApps(): array
    {
        return ['chat', 'calls', 'notifications', 'mate'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $matched = Contact::query()
            ->where('user_id', $user->id)
            ->whereNotNull('matched_user_id')
            ->count();

        if ($matched === 0) {
            return null;
        }

        return $this->entry($this->count($matched, 'contact').' on Atutu', StatusTone::NEUTRAL, $matched);
    }
}

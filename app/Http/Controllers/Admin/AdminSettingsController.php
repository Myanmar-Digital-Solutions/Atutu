<?php

namespace App\Http\Controllers\Admin;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Settings\Services\MailDiagnostics;
use App\Modules\Settings\Services\SettingsGroupEditor;
use App\Modules\Settings\Support\SettingsSchema;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminSettingsController extends Controller
{
    public function __construct(
        private readonly SettingsSchema $schema,
        private readonly SettingsGroupEditor $editor,
    ) {}

    public function index(): RedirectResponse
    {
        return redirect()->route('admin.settings.show', 'general');
    }

    public function show(Request $request, string $group, MailDiagnostics $mail): View
    {
        $payload = $this->editor->read($request, $group);

        return view('admin.settings.show', [
            'groups' => $this->schema->groups(),
            'groupSlug' => $group,
            'group' => $payload['definition'],
            'fields' => $payload['fields'],
            'values' => $payload['values'],
            'configured' => $payload['configured'],
            'secretSet' => $payload['secretSet'],
            'options' => $payload['options'],
            'mail' => $group === 'mail' ? $mail->snapshot() : null,
        ]);
    }

    public function update(Request $request, string $group, AuditLogger $audit): RedirectResponse
    {
        $this->editor->save($request, $group, $audit);

        return redirect()
            ->route('admin.settings.show', $group)
            ->with('status', 'Settings saved.');
    }

    public function sendTestMail(Request $request, AuditLogger $audit, MailDiagnostics $mail): RedirectResponse
    {
        $validated = $request->validate([
            'recipient' => ['required', 'email', 'max:255'],
        ]);

        $result = $mail->sendTest($validated['recipient'], $request->user()?->id);

        $audit->log('settings.mail.test', null, null, [
            'recipient' => $validated['recipient'],
            'ok' => $result['ok'],
            'error' => $result['error'] === null ? null : mb_substr($result['error'], 0, 500),
        ]);

        if (! $result['ok']) {
            return redirect()
                ->route('admin.settings.show', 'mail')
                ->withErrors(['recipient' => 'Test email failed: '.mb_substr((string) $result['error'], 0, 300)]);
        }

        return redirect()
            ->route('admin.settings.show', 'mail')
            ->with('status', 'Test email sent to '.$validated['recipient'].'.');
    }
}

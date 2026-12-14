<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\MessageTemplate;
use App\Services\Messaging\MessageTemplates;
use App\Services\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** G2-02: Settings → Message templates. A saved template replaces the default; "reset" deletes it. */
class MessageTemplateController extends Controller
{
    public function index(): Response
    {
        $tenant = TenantContext::getTenant() ?? abort(403, 'No active tenant selected.');

        $templates = [];
        foreach (MessageTemplates::KEYS as $key) {
            foreach (MessageTemplates::CHANNELS as $channel) {
                foreach (MessageTemplates::LOCALES as $locale) {
                    $templates[$key][$channel][$locale] = [
                        ...MessageTemplates::get($key, $channel, $locale),
                        'default' => MessageTemplates::default($key, $channel, $locale),
                    ];
                }
            }
        }

        return Inertia::render('Master/Settings/MessageTemplates', [
            'templates' => $templates,
            'placeholders' => MessageTemplates::PLACEHOLDERS,
            'maxBody' => MessageTemplates::MAX_BODY,
            'maxSubject' => MessageTemplates::MAX_SUBJECT,
            'companyName' => $tenant->name,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $this->validateTarget($request, [
            'subject' => ['nullable', 'required_if:channel,email', 'string', 'max:'.MessageTemplates::MAX_SUBJECT],
            'body' => ['required', 'string', 'max:'.(MessageTemplates::MAX_BODY[$request->input('channel')] ?? 1000)],
        ]);

        $errors = [];
        foreach (['subject', 'body'] as $field) {
            $unknown = MessageTemplates::unknownPlaceholders((string) ($validated[$field] ?? ''));
            if ($unknown) {
                $errors[$field] = 'Tidak dikenali (Unknown): '.implode(', ', array_map(fn ($p) => '{'.$p.'}', $unknown));
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        MessageTemplate::updateOrCreate(
            ['key' => $validated['key'], 'channel' => $validated['channel'], 'locale' => $validated['locale']],
            [
                'subject' => $validated['channel'] === 'email' ? $validated['subject'] : null,
                'body' => str_replace(["\r\n", "\r"], "\n", $validated['body']),
                'updated_by' => auth()->id(),
            ],
        );

        return back()->with('success', 'Templat disimpan. (Template saved.)');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $validated = $this->validateTarget($request);

        MessageTemplate::where($validated)->delete();

        return back()->with('success', 'Templat asal digunakan semula. (Default restored.)');
    }

    /** @return array{key: string, channel: string, locale: string, subject?: ?string, body?: string} */
    private function validateTarget(Request $request, array $extra = []): array
    {
        return $request->validate([
            'key' => ['required', Rule::in(MessageTemplates::KEYS)],
            'channel' => ['required', Rule::in(MessageTemplates::CHANNELS)],
            'locale' => ['required', Rule::in(MessageTemplates::LOCALES)],
            ...$extra,
        ]);
    }
}

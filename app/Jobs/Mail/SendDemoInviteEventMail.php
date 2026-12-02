<?php
namespace App\Jobs\Mail;

use App\Models\DemoInvite;

/** Tells the admin who issued a demo link that the prospect opened / finished it. */
class SendDemoInviteEventMail extends BaseMailJob
{
    public function __construct(public int $inviteId, public string $event = 'opened') {}

    public function handle(): void
    {
        $invite = DemoInvite::with('creator')->find($this->inviteId);
        if (! $invite?->creator?->email) {
            return;
        }
        $watched = $this->event === 'watched';
        $name    = e($invite->name);

        $this->sendCs(
            [$invite->creator->email],
            ($watched ? __('Demo watched') : __('Demo opened')) . ' – ' . $invite->name . ' | ' . getOption('app_name'),
            [
                'eyebrow' => $watched ? __('Demo watched') : __('Demo opened'), 'eyebrowColor' => '#185FA5',
                'title'   => $watched ? __(':name went through the demo', ['name' => $invite->name]) : __(':name opened the demo', ['name' => $invite->name]),
                'blocks'  => [
                    ['type' => 'text', 'html' => $watched
                        ? __(':name has gone through most of the guided demo — a good moment to follow up.', ['name' => "<strong>{$name}</strong>"])
                        : __(':name just opened the guided demo link you sent.', ['name' => "<strong>{$name}</strong>"])],
                    ['type' => 'panel', 'variant' => 'blue', 'title' => __('Prospect'), 'rows' => [
                        ['k' => __('Name'), 'v' => $invite->name],
                        ['k' => __('Email'), 'v' => $invite->email ?: '—'],
                        ['k' => __('Phone'), 'v' => $invite->phone ?: '—'],
                    ]],
                    ['type' => 'button', 'url' => route('admin.demo_invites.index'), 'label' => __('View demo links')],
                ],
            ]
        );
    }
}

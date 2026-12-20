<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Services\SupportTicketService;
use Illuminate\Http\Request;

/** Admin side of the reusable support rail — the inbox, the thread, replies and status control. */
class SupportController extends Controller
{
    /** Requester-type tabs on the inbox: ?role=slug → the role stored on each ticket. */
    private const ROLE_TABS = [
        'owners'           => USER_ROLE_OWNER,
        'affiliates'       => USER_ROLE_AFFILIATE,
        'tenants'          => USER_ROLE_TENANT,
        'finance-partners' => USER_ROLE_FINANCE_PARTNER,
        'maintainers'      => USER_ROLE_MAINTAINER,
    ];

    public function __construct(private SupportTicketService $support)
    {
    }

    public function index(Request $request)
    {
        $status = is_string($request->input('status')) ? $request->input('status') : null;
        $search = is_string($request->input('search')) ? trim($request->input('search')) : null;

        // Unknown or tampered values fall back to the All tab.
        $roleTab = $request->input('role');
        $roleTab = is_string($roleTab) && isset(self::ROLE_TABS[$roleTab]) ? $roleTab : null;
        $role    = $roleTab ? self::ROLE_TABS[$roleTab] : null;

        $tickets = SupportTicket::with('requester')
            ->when($role, fn ($q) => $q->where('requester_role', $role))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($search, function ($q, $s) {
                $q->where(function ($w) use ($s) {
                    $w->where('subject', 'like', "%{$s}%")
                      ->orWhereHas('requester', fn ($r) => $r->where('first_name', 'like', "%{$s}%")->orWhere('last_name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%"));
                });
            })
            // Waiting-on-admin first, then most recent.
            ->orderByDesc('admin_unread')
            ->latest('last_reply_at')
            ->paginate(20)
            ->withQueryString();

        // Status counts follow the selected tab, so the numbers always match the list below them.
        $byStatus = SupportTicket::query()
            ->when($role, fn ($q) => $q->where('requester_role', $role))
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = [
            'open'     => (int) ($byStatus[SupportTicket::STATUS_OPEN] ?? 0),
            'answered' => (int) ($byStatus[SupportTicket::STATUS_ANSWERED] ?? 0),
            'resolved' => (int) ($byStatus[SupportTicket::STATUS_RESOLVED] ?? 0),
            'closed'   => (int) ($byStatus[SupportTicket::STATUS_CLOSED] ?? 0),
        ];

        return view('admin.support.index', [
            'tickets'   => $tickets,
            'counts'    => $counts,
            'status'    => $status,
            'roleTab'   => $roleTab,
            'roleTabs'  => $this->roleTabs(),
            'search'    => $search,
            'pageTitle' => __('Support'),
        ]);
    }

    /**
     * One tab per account type with its thread total and how many still wait on us (same rule as the
     * sidebar badge). Maintainers only get a tab once one of them has written in.
     */
    private function roleTabs(): array
    {
        $byRole = SupportTicket::query()
            ->selectRaw('requester_role, COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN admin_unread = 1 AND status <> ? THEN 1 ELSE 0 END) as waiting', [SupportTicket::STATUS_CLOSED])
            ->groupBy('requester_role')
            ->get();

        $labels = [
            'owners' => __('Owners'), 'affiliates' => __('Affiliates'), 'tenants' => __('Tenants'),
            'finance-partners' => __('Finance partners'), 'maintainers' => __('Maintainers'),
        ];

        $tabs = ['' => ['label' => __('All'), 'total' => (int) $byRole->sum('total'), 'waiting' => (int) $byRole->sum('waiting')]];
        foreach (self::ROLE_TABS as $slug => $role) {
            $row   = $byRole->firstWhere('requester_role', $role);
            $total = (int) ($row->total ?? 0);
            if ($slug === 'maintainers' && $total === 0) {
                continue;
            }
            $tabs[$slug] = ['label' => $labels[$slug], 'total' => $total, 'waiting' => (int) ($row->waiting ?? 0)];
        }

        return $tabs;
    }

    public function show(SupportTicket $ticket)
    {
        $this->support->markRead($ticket, 'admin');

        return view('admin.support.show', [
            'ticket'    => $ticket->load('replies.author', 'requester'),
            'pageTitle' => __('Support'),
        ]);
    }

    public function reply(Request $request, SupportTicket $ticket)
    {
        if ($ticket->isClosed()) {
            return back()->with('error', __('This ticket is closed. Reopen it to reply.'));
        }

        $data = $request->validate(['body' => 'required|string|max:5000']);
        $this->support->reply($ticket, auth()->user(), $data['body'], true);

        return back()->with('success', __('Reply sent to the requester.'));
    }

    public function updateStatus(Request $request, SupportTicket $ticket)
    {
        $data = $request->validate([
            'status' => 'required|in:' . implode(',', [
                SupportTicket::STATUS_OPEN, SupportTicket::STATUS_ANSWERED,
                SupportTicket::STATUS_RESOLVED, SupportTicket::STATUS_CLOSED,
            ]),
        ]);

        $this->support->setStatus($ticket, $data['status']);

        return back()->with('success', __('Ticket marked as :status.', ['status' => $data['status']]));
    }
}

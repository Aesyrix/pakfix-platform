<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BlogPost;
use App\Models\Booking;
use App\Models\CmsPage;
use App\Models\CommissionPayment;
use App\Models\ContactMessage;
use App\Models\Dispute;
use App\Models\Faq;
use App\Models\ServiceCategory;
use App\Models\TechnicianProfile;
use App\Models\Testimonial;
use App\Models\User;
use App\Models\UserReport;
use App\Services\Marketplace\CoverageMap;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The admin landing page for the content phase: what exists, what needs
 * attention, and who changed what recently. The full operations dashboard
 * (bookings, revenue, disputes) is Phase 9.
 */
class OverviewController extends Controller
{
    public function __invoke(Request $request, CoverageMap $coverage): JsonResponse
    {
        $user = $request->user();

        return ApiResponse::success([
            'content' => [
                'published_posts' => BlogPost::published()->count(),
                'draft_posts' => BlogPost::where('status', BlogPost::STATUS_DRAFT)->count(),
                'pages' => CmsPage::count(),
                'faqs' => Faq::count(),
                'testimonials' => Testimonial::count(),
                'active_categories' => ServiceCategory::active()->count(),
                'local_pages' => $coverage->localPages()->count(),
            ],
            'marketplace' => [
                'customers' => User::role('customer')->count(),
                'verified_professionals' => TechnicianProfile::publiclyVisible()->count(),
                'pending_professionals' => TechnicianProfile::where('verification_status', VerificationStatus::Pending->value)->count(),
                'active_bookings' => $user->can('bookings.view.any')
                    ? Booking::query()->whereNotIn('status', ['customer_confirmed', 'cancelled', 'refunded', 'disputed'])->count()
                    : 0,
            ],
            'inbox' => [
                'unhandled_contact_messages' => ContactMessage::unhandled()->count(),
                'open_reports' => $user->can('messages.moderate') ? UserReport::query()->unresolved()->count() : 0,
                'open_disputes' => $user->can('disputes.view.any') ? Dispute::query()->open()->count() : 0,
                // Commission payments professionals reported, waiting to be checked.
                'payments_to_check' => $user->can('settings.manage') ? CommissionPayment::where('status', CommissionPayment::PENDING)->count() : 0,
            ],
            // Only people who can read the audit log see who did what.
            'recent_activity' => $user->can('audit.view')
                ? AuditLog::with('actor:id,name')
                    ->latest('created_at')
                    ->limit(10)
                    ->get()
                    ->map(fn (AuditLog $log) => [
                        'action' => $log->action,
                        'description' => $log->description,
                        'actor' => $log->actor?->name,
                        'created_at' => $log->created_at?->toIso8601String(),
                    ])
                    ->all()
                : [],
            'permissions' => [
                'content' => $user->can('content.manage'),
                'blog' => $user->can('blog.manage'),
                'services' => $user->can('services.manage'),
                'settings' => $user->can('settings.manage'),
                'inbox' => $user->can('support.tickets.view.any'),
                'verifications' => $user->can('technicians.verify'),
                'reports' => $user->can('messages.moderate'),
                'disputes' => $user->can('disputes.view.any'),
                'users' => $user->can('users.view'),
                'manage_users' => $user->can('users.manage'),
                'bookings' => $user->can('bookings.view.any'),
                'cancel_bookings' => $user->can('bookings.cancel'),
                'clear_strikes' => $user->can('technicians.suspend'),
            ],
        ]);
    }
}

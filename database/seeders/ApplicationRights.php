<?php

namespace Database\Seeders;

use Illuminate\Support\Collection;

class ApplicationRights
{
    public static function definitions(): Collection
    {
        return collect([
            ['name' => 'email_templates.view', 'label' => 'View email templates', 'description' => 'Read organization email templates.'],
            ['name' => 'email_templates.manage', 'label' => 'Manage email templates', 'description' => 'Customize organization email templates.'],
            ['name' => 'organization_subscription.view', 'label' => 'View organization subscription', 'description' => 'Read organization limits and usage.'],
            ['name' => 'profile.view', 'label' => 'View own profile', 'description' => 'Access the authenticated user profile.'],
            ['name' => 'users.view', 'label' => 'View users', 'description' => 'Read user records.'],
            ['name' => 'users.manage', 'label' => 'Manage users', 'description' => 'Create, update, and deactivate users.'],
            ['name' => 'grades.view', 'label' => 'View grades', 'description' => 'Read organization grades and user grade history.'],
            ['name' => 'grades.manage', 'label' => 'Manage grades', 'description' => 'Create grades and manage user grade history.'],
            ['name' => 'user-documents.view', 'label' => 'View user documents', 'description' => 'Read and securely download member documents.'],
            ['name' => 'user-documents.upload', 'label' => 'Upload user documents', 'description' => 'Upload and replace member documents.'],
            ['name' => 'user-documents.delete', 'label' => 'Delete user documents', 'description' => 'Delete member documents from private storage.'],
            ['name' => 'groups.view', 'label' => 'View groups', 'description' => 'Read user groups and their rights.'],
            ['name' => 'groups.manage', 'label' => 'Manage groups', 'description' => 'Create, update, and delete user groups.'],
            ['name' => 'rights.view', 'label' => 'View rights', 'description' => 'Read available application rights.'],
            ['name' => 'locations.view', 'label' => 'View locations', 'description' => 'Read locations and assigned users.'],
            ['name' => 'locations.manage', 'label' => 'Manage locations', 'description' => 'Create, update, and delete locations.'],
            ['name' => 'services.view', 'label' => 'View services', 'description' => 'Read services.'],
            ['name' => 'services.create', 'label' => 'Create services', 'description' => 'Create services.'],
            ['name' => 'services.update', 'label' => 'Update services', 'description' => 'Update services and toggle active status.'],
            ['name' => 'services.delete', 'label' => 'Delete services', 'description' => 'Delete services.'],
            ['name' => 'services.restore', 'label' => 'Restore services', 'description' => 'Restore deleted services.'],
            ['name' => 'services.manage', 'label' => 'Manage services', 'description' => 'Manage all service actions.'],
            ['name' => 'sms.view', 'label' => 'View SMS messages', 'description' => 'Read sent, pending, and failed SMS messages.'],
            ['name' => 'articles.view', 'label' => 'View articles', 'description' => 'Read articles.'],
            ['name' => 'articles.create', 'label' => 'Create articles', 'description' => 'Create articles.'],
            ['name' => 'articles.update', 'label' => 'Update articles', 'description' => 'Update articles.'],
            ['name' => 'articles.delete', 'label' => 'Delete articles', 'description' => 'Delete articles.'],
            ['name' => 'articles.manage', 'label' => 'Manage articles', 'description' => 'Manage all article actions.'],
            ['name' => 'events.view', 'label' => 'View events', 'description' => 'Read events and event occurrences.'],
            ['name' => 'events.manage', 'label' => 'Manage events', 'description' => 'Create, update, and delete events.'],
            ['name' => 'events.scope_own', 'label' => 'Only own events', 'description' => 'Restrict events, occurrences, check-ins and member lists to events where the user is the instructor (ignored with events.manage).'],
            ['name' => 'event_participants.view', 'label' => 'View event participants', 'description' => 'Read event occurrence participants.'],
            ['name' => 'event_participants.manage', 'label' => 'Manage event participants', 'description' => 'Add and remove event occurrence participants.'],
            ['name' => 'checkins.manage', 'label' => 'Manage check-ins', 'description' => 'Search members and confirm reception check-ins.'],
            ['name' => 'checkins.override', 'label' => 'Override check-ins', 'description' => 'Allow explicit reception check-in overrides for invalid access.'],
            ['name' => 'payments.view', 'label' => 'View payments', 'description' => 'Read payment records.'],
            ['name' => 'payments.create', 'label' => 'Create payments', 'description' => 'Register payments.'],
            ['name' => 'payments.update', 'label' => 'Update payments', 'description' => 'Update payment payable model links.'],
            ['name' => 'payments.manage', 'label' => 'Manage payments', 'description' => 'Manage all payment actions.'],
            ['name' => 'dashboard.view', 'label' => 'View dashboard', 'description' => 'Read tenant dashboard aggregates.'],
            ['name' => 'reports.view', 'label' => 'View financial reports', 'description' => 'Read tenant financial aggregates.'],
            ['name' => 'reports.export', 'label' => 'Export financial reports', 'description' => 'Generate and download financial exports.'],
            ['name' => 'segments.view', 'label' => 'View segments', 'description' => 'Read and evaluate saved member segments.'],
            ['name' => 'segments.manage', 'label' => 'Manage segments', 'description' => 'Create, update, and delete saved member segments.'],
            ['name' => 'campaigns.view', 'label' => 'View campaigns', 'description' => 'Read campaigns, recipient previews, and delivery statistics.'],
            ['name' => 'campaigns.manage', 'label' => 'Manage campaigns', 'description' => 'Create, edit, schedule, and cancel mass e-mail/SMS/push campaigns.'],
            ['name' => 'gdpr.export', 'label' => 'Export personal data', 'description' => 'Access and export personal data for tenant users.'],
            ['name' => 'gdpr.process', 'label' => 'Process GDPR requests', 'description' => 'Rectify data and process erasure requests.'],
            ['name' => 'smtp_settings.view', 'label' => 'View SMTP settings', 'description' => 'Read the organization outgoing mail (SMTP) settings.'],
            ['name' => 'smtp_settings.manage', 'label' => 'Manage SMTP settings', 'description' => 'Create, update, and delete the organization outgoing mail (SMTP) settings.'],
        ])
            ->merge(LocationGroupRightsSeeder::rights())
            ->merge(CustomFieldRightsSeeder::rights());
    }
}

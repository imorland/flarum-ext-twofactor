<x-mail::plain.notification>
{!! $translator->trans($blueprint->emailBodyKey(), [
    // Translations made before the greeting moved to core's layout still use it.
    '{recipient_display_name}' => $user->display_name,
    '{forum_url}' => $url->to('forum')->base(),
    '{type}' => $translator->trans('ianm-twofactor.email.status_type.'.$blueprint->type())
]) !!}
</x-mail::plain.notification>

<x-mail::plain.notification>
{!! $translator->trans($blueprint->emailBodyKey(), [
    '{recipient_display_name}' => $user->display_name,
    '{forum_url}' => $url->to('forum')->base(),
    '{type}' => $translator->trans('ianm-twofactor.email.status_type.'.$blueprint->type())
]) !!}
</x-mail::plain.notification>

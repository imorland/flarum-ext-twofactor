<x-mail::html.notification>
{!! $formatter->convert($translator->trans($blueprint->emailBodyKey(), [
    '{recipient_display_name}' => $user->display_name,
    '{forum_url}' => $url->to('forum')->base(),
    '{type}' => $translator->trans('ianm-twofactor.email.status_type.'.$blueprint->type())
])) !!}
</x-mail::html.notification>

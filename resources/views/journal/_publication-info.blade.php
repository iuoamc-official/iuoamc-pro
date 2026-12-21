@php
    $policy = $journal->setting('fee_policy');
    $frequency = $journal->setting('publication_frequency');
    $minimumReviews = max(1, (int) $journal->setting('minimum_peer_reviews', 2));
@endphp
<aside class="public-container journal-publication-info" aria-label="{{ __('journal_archive.guide') }}">
    <div class="journal-publication-heading">
        <strong>{{ __('journal_archive.guide') }}</strong>
        @if ($frequency)
            <span>{{ __('journal.frequencies.'.$frequency) }}</span>
        @endif
    </div>
    @if ($policy)
        <p>{{ __('journal.fee_policies.'.$policy) }}@if ($policy === 'no_fees') · {{ __('journal_archive.payment') }}@endif</p>
    @endif
    <details>
        <summary>{{ __('journal_archive.review') }}</summary>
        <p>{{ __('journal_archive.screening', ['count' => $minimumReviews]) }}</p>
        <p>{{ __('journal_archive.archive') }}</p>
    </details>
    <nav aria-label="{{ __('journal_archive.links') }}">
        @unless (request()->routeIs('journal.public.submissions.create'))
            <a href="{{ route('journal.public.submissions.create', ['locale' => app()->getLocale()]) }}">{{ __('journal.submit_manuscript') }}</a>
        @endunless
        <a href="{{ route('journal.public.issues.index', ['locale' => app()->getLocale()]) }}">{{ __('journal.issues') }}</a>
        <a href="{{ route('journal.public.policies', ['locale' => app()->getLocale()]) }}">{{ __('journal.policies') }}</a>
    </nav>
</aside>

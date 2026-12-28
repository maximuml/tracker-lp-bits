@props(['row'])
<tr class="nx-cards__card">
    <td class="nx-cards__main">
        <div class="flex items-start gap-2">
            <i class="{{ $row->stateIcon()[0] }}" role="img" aria-label="{{ $row->stateIcon()[1] }}" title="{{ $row->stateIcon()[2] }}"></i>
            <div>
                @if ($row->sticky)
                    <i class="sticky" role="img" aria-label="{{ __('forums.title_sticky') }}" title="{{ __('forums.title_sticky') }}"></i>&nbsp;&nbsp;
                @endif
                <a href="{{ request()->getPathInfo() }}?action=viewtopic&amp;forumid={{ $row->forumId }}&amp;topicid={{ $row->id }}"@if ($row->tooltipId !== null) data-domtt-src="{{ $row->tooltipId }}"@endif>@if ($row->hlcolor > 0)<b class="nx-hl-{{ $row->hlcolor }}">{{ $row->subject }}</b>@else{{ $row->subject }}@endif</a>
                @if ($row->visiblePages !== [])
                    [<i class="multipage" role="img" aria-label="{{ __('forums.title_multipage') }}" title="{{ __('forums.title_multipage') }}"></i>
                    @foreach ($row->visiblePages as $p)
                        @if ($p === '…') … @else <a href="{{ request()->getPathInfo() }}?action=viewtopic&amp;topicid={{ $row->id }}&amp;page={{ $p - 1 }}">{{ $p }}</a>@endif
                    @endforeach
                    ]
                @endif
                @if ($row->jumpToPostId !== null)
                    &nbsp;&nbsp;<a href="{{ request()->getPathInfo() }}?action=viewtopic&amp;forumid={{ $row->forumId }}&amp;topicid={{ $row->id }}&amp;page=p{{ $row->jumpToPostId }}#pid{{ $row->jumpToPostId }}" title="{{ __('forums.title_jump_to_unread') }}"><span class="small new"><b>{{ __('forums.text_new') }}</b></span></a>
                @endif
            </div>
        </div>
    </td>
    <td class="nx-cards__meta text-center">{{ $row->author }}<br /><span class="nx-cards__only">&nbsp;· </span>@if ($row->firstAddedRecent)<span class="new small">{{ $row->firstAdded }}</span>@else<span class="text-nxm-text-dim small">{{ $row->firstAdded }}</span>@endif<span class="nx-cards__only">&nbsp;·&nbsp;</span></td>
    <td class="nx-cards__meta text-center">{{ $row->replies }}<span class="nx-cards__wide"> / </span><span class="nx-cards__only"> {{ trans_choice('forums.card_replies', $row->replies) }} · </span><span class="text-nxm-text-dim">{{ number_format($row->views) }}</span><span class="nx-cards__only"> {{ trans_choice('forums.card_views', $row->views) }}</span></td>
    <td class="nx-cards__meta nx-cards__meta--line whitespace-nowrap text-center"><span class="nx-cards__only">{{ __('forums.col_last_post') }}: </span><x-time :value="$row->lastPostAt" /><br /><span class="nx-cards__only">&nbsp;· </span>{{ $row->lastPoster }}</td>
</tr>

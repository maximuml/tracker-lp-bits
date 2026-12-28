@props(['row'])
<tr class="nx-cards__card">
    <td class="nx-cards__main">
        <div class="flex items-start gap-2">
            <i class="{{ $row->hasUnread ? 'unlockednew' : 'unlocked' }}" role="img" aria-label="{{ $row->hasUnread ? 'unread' : 'read' }}" title="{{ $row->hasUnread ? __('forums.title_unread') : __('forums.title_read') }}"></i>
            <div>
                <a href="{{ request()->getPathInfo() }}?action=viewforum&amp;forumid={{ $row->id }}"><b class="big">{{ $row->name }}</b></a>
                @if ($row->postsToday > 0)
                    <span class="ml-1.5">({{ __('forums.text_today') }}<b class="new">{{ $row->postsToday }}</b>)</span>
                @endif
                <br />{{ $row->description }}
            </div>
        </div>
    </td>
    <td class="nx-cards__meta text-center">{{ number_format($row->topicCount) }}<span class="nx-cards__only"> {{ trans_choice('forums.card_topics', $row->topicCount) }} ·&nbsp;</span></td>
    <td class="nx-cards__meta text-center">{{ number_format($row->postCount) }}<span class="nx-cards__only"> {{ trans_choice('forums.card_posts', $row->postCount) }}</span></td>
    <td class="nx-cards__last whitespace-nowrap @if ($row->lastPost === null) nx-cards__hidden @endif"><x-forum.last-post :post="$row->lastPost" /></td>
    <td class="nx-cards__hidden">
        @if ($row->moderators !== null)
            {{ $row->moderators }}
        @else
            <a href="/web/contactstaff"><i>{{ __('forums.text_apply_now') }}</i></a>
        @endif
    </td>
</tr>

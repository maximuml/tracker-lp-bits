@props(['list'])
<x-page :title="$list->forumName" :subtitle="trim($list->siteName).' › '.trim(__('forums.text_forums'))" width="list">
@if (! $list->mayPost)
    <p><i>{{ __('forums.text_unpermitted_starting_new_topics') }}</i></p>
@endif
<div class="my-1 flex items-center justify-between px-1 py-0.5">
    <div>
        @if ($list->moderators !== null)
            &nbsp;&nbsp;<i class="forum_mod" role="img" aria-label="{{ __('forums.col_moderator') }}" title="{{ __('forums.col_moderator') }}"></i>&nbsp;{{ $list->moderators }}
        @endif
    </div>
    <div class="whitespace-nowrap">
        @if ($list->mayPost)
            <a class="nx-btn nx-btn--primary nx-btn--sm" href="{{ request()->getPathInfo() }}?action=newtopic&amp;forumid={{ $list->forumId }}">{{ __('forums.title_new_topic') }}</a>
        @endif
    </div>
</div>
@if ($list->topics !== [])
    <x-data-table :caption="$list->forumName" captionHidden class="nx-cards">
        <x-slot:head>
            <thead>
                <tr>
                    <th class="w-[99%]" scope="col">{{ __('forums.col_topic') }}</th>
                    <th scope="col"><a href="{{ request()->getPathInfo() }}?action=viewforum&amp;forumid={{ $list->forumId }}{{ $list->addParam() }}&amp;sort={{ $list->sortToggles()['first'] }}" title="{{ $list->sortToggles()['firstTitle'] }}">{{ __('forums.col_author') }}</a></th>
                    <th scope="col">{{ __('forums.col_replies') }}/{{ __('forums.col_views') }}</th>
                    <th scope="col"><a href="{{ request()->getPathInfo() }}?action=viewforum&amp;forumid={{ $list->forumId }}{{ $list->addParam() }}&amp;sort={{ $list->sortToggles()['last'] }}" title="{{ $list->sortToggles()['lastTitle'] }}">{{ __('forums.col_last_post') }}</a></th>
                </tr>
            </thead>
        </x-slot:head>
        @foreach ($list->topics as $row)
            <x-forum.topic-row :row="$row" />
        @endforeach
        <tr class="nx-cards__tools">
            <td>
                <form method="get" action="/forums" class="flex items-center gap-1.5"><input type="hidden" name="action" value="viewforum" /><input type="hidden" name="forumid" value="{{ $list->forumId }}" /><label><b>{{ __('forums.text_fast_search') }}</b><input type="text" class="w-[11.25rem]" name="search" /></label>&nbsp;<x-button type="submit" size="sm">{{ __('forums.text_go') }}</x-button></form>
            </td>
            <td colspan="3">
                <button type="button" id="order" class="nx-btn nx-btn--sm" aria-expanded="false" aria-controls="orderlist">{{ __('forums.text_order') }}</button>
                <div id="orderlist" class="dropmenu nx-hidden"><ul>
                    <li><a href="{{ request()->getPathInfo() }}?action=viewforum&amp;forumid={{ $list->forumId }}{{ $list->addParam() }}&amp;sort=firstpostdesc">{{ __('forums.text_topic_desc') }}</a></li>
                    <li><a href="{{ request()->getPathInfo() }}?action=viewforum&amp;forumid={{ $list->forumId }}{{ $list->addParam() }}&amp;sort=firstpostasc">{{ __('forums.text_topic_asc') }}</a></li>
                    <li><a href="{{ request()->getPathInfo() }}?action=viewforum&amp;forumid={{ $list->forumId }}{{ $list->addParam() }}&amp;sort=lastpostdesc">{{ __('forums.text_post_desc') }}</a></li>
                    <li><a href="{{ request()->getPathInfo() }}?action=viewforum&amp;forumid={{ $list->forumId }}{{ $list->addParam() }}&amp;sort=lastpostasc">{{ __('forums.text_post_asc') }}</a></li>
                </ul>
                </div>
            </td>
        </tr>
    </x-data-table>
    <x-pagination :page="$list->page + 1" :pages="$list->pages" :href="$list->pagerHref().'page={page}'" :prev-label="__('functions.text_prev')" :next-label="__('functions.text_next')" :zero-based="true" />
    @foreach ($list->tooltips as $tip)
        @if ($loop->first)<div class="nx-hidden">@endif
        <div id="{{ $tip['id'] }}">{{ $tip['content'] }}@if($tip['contentTail'] ?? '')<br />{{ $tip['contentTail'] }}@endif</div>
        @if ($loop->last)</div>@endif
    @endforeach
@else
    <p>{{ __('forums.text_no_topics_found') }}</p>
@endif
</x-page>

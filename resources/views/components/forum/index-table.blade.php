@props(['sections'])
<x-data-table :caption="trim(__('forums.text_forums'))" captionHidden class="nx-cards">
    @foreach ($sections as $section)
        <tr class="nx-cards__section">
            <th class="w-[99%] bg-nxm-surface-alt font-semibold" scope="col">{{ $section->name }}</th>
            <th class="bg-nxm-surface-alt font-semibold" scope="col">{{ __('forums.col_topics') }}</th>
            <th class="bg-nxm-surface-alt font-semibold" scope="col">{{ __('forums.col_posts') }}</th>
            <th class="bg-nxm-surface-alt font-semibold" scope="col">{{ __('forums.col_last_post') }}</th>
            <th class="bg-nxm-surface-alt font-semibold" scope="col">{{ __('forums.col_moderator') }}</th>
        </tr>
        @foreach ($section->forums as $row)
            <x-forum.forum-row :row="$row" />
        @endforeach
    @endforeach
</x-data-table>

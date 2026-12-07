@extends('layouts.app')

@section('title', __('viewsnatches.head_snatch_detail'))

@section('content')
<x-page :title="__('viewsnatches.head_snatch_detail')" :subtitle="$vm->torrentName" width="list">
<x-slot:actions><a class="nx-btn nx-btn--secondary" href="/web/details/{{ (int) $vm->id }}">{{ __('functions.text_view') }}</a></x-slot:actions>
@if ($vm->count)
<p>{{ __('viewsnatches.text_users_top_finished_recently') }}</p>
<x-data-table :caption="__('viewsnatches.text_snatch_detail_for').' '.$vm->torrentName" :caption-hidden="true">
    <x-slot:head>
        <thead>
            <tr><th scope="col">{{ __('viewsnatches.col_username') }}</th>@if ($vm->canViewConfidential)<th scope="col">{{ __('viewsnatches.col_ip') }}</th>@endif<th scope="col">{{ __('viewsnatches.col_uploaded') }}/{{ __('viewsnatches.col_downloaded') }}</th><th scope="col">{{ __('viewsnatches.col_ratio') }}</th><th scope="col">{{ __('viewsnatches.col_se_time') }}</th><th scope="col">{{ __('viewsnatches.col_le_time') }}</th><th scope="col">{{ __('viewsnatches.col_when_completed') }}</th><th scope="col">{{ __('viewsnatches.col_last_action') }}</th><th scope="col">{{ __('viewsnatches.col_report_user') }}</th></tr>
        </thead>
    </x-slot:head>
    @foreach ($vm->rows as $row)
        <tr @class(['bg-nxm-highlight-ok' => $row['highlight']])><td class="text-center">@if ($row['anonymous']){{ __('viewsnatches.text_anonymous') }}@if ($row['revealName'])<br />({{ $row['name'] }})@endif
@else{{ $row['name'] }}@endif</td>@if ($vm->canViewConfidential)<td class="text-center"><span class='whitespace-nowrap'>{{ $row['ip'] }}</span></td>@endif<td class="text-center">{{ $row['trafficUp'] }}<br />{{ $row['trafficDown'] }}</td><td class="text-center"><x-status-pill :cls="$row['ratioClass'] ?? null">{{ $row['ratioText'] }}</x-status-pill></td><td class="text-center">{{ $row['seedtime'] }}</td><td class="text-center">{{ $row['leechtime'] }}</td><td class="text-center">{{ $row['completedAt'] }}</td><td class="text-center">{{ $row['lastAction'] }}</td><td class="text-center">@if ($row['reportLinked'])<a class="nx-btn nx-btn--sm inline-flex items-center gap-1" href="/web/report?user={{ $row['reportUserId'] }}"><i class="dt_report" aria-hidden="true"></i>{{ __('viewsnatches.title_report') }}</a>@else<i class="dt_report" role="img" aria-label="{{ __('viewsnatches.title_report') }}" title="{{ __('viewsnatches.title_report') }}"></i>@endif</td></tr>
    @endforeach
</x-data-table>
{{ $vm->pagerbottom ?? '' }}
@else
<x-empty-state :title="__('viewsnatches.std_sorry')" :description="__('viewsnatches.std_no_snatched_users')" />
@endif
</x-page>
@endsection

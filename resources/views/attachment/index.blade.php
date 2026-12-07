<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ $vm->theme }}" data-fontsize="{{ $vm->fontSize }}">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('attachment.head_attachment') }}</title>
<link rel="stylesheet" href="{{ \App\Support\AssetAppender::versionedSrc('css/modern.css') }}" type="text/css">
@if (\App\Support\Style::packThemeCssPath($vm->css_uri) !== null)
<link rel="stylesheet" href="{{ \App\Support\AssetAppender::versionedSrc(\App\Support\Style::packThemeCssPath($vm->css_uri)) }}" type="text/css">
@endif
</head>
<body class="inframe">
<div>
{{ $vm->script ?? '' }}
@if ($vm->enableAttachment ?? false)
    <form enctype="multipart/form-data" name="attachment" method="post" action="/web/attachments/upload?callback_func={{ $vm->callback_func }}">
    @csrf
    <div class="nx-attach-controls">
    <input type="file" name="file[]" multiple aria-label="{{ __('attachment.submit_upload') }}" @if (! $vm->count_left) disabled="disabled"@endif />
    <label><input type="checkbox" name="altsize" value="yes"@if ($vm->altsize == 'yes') checked="checked"@endif /> {{ __('attachment.text_small_thumbnail')}}</label>
    <button type="submit" class="nx-postbtn" name="submit" value="{{ __('attachment.submit_upload')}}"@if (! $vm->count_left) disabled="disabled"@endif  data-submit-once>{{ __('attachment.submit_upload')}}</button>
    </div>
    <div class="nx-attach-info">
    @if ($vm->warning)
        <span class="striking">{{ $vm->warning }}</span>
    @else
        <b>{{ __('attachment.text_left')}}</b><span class="text-nxm-danger">{{ $vm->count_left }}</span>{{ __('attachment.text_of')}}{{ $vm->count_limit }}&nbsp;&nbsp;<b>{{ __('attachment.text_size_limit')}}</b>{{ \App\Support\Format::size($vm->size_limit) }}&nbsp;&nbsp;<b>{{ __('attachment.text_file_extensions')}}</b>
        <span title="{{ $vm->allowedextsblock }}"><i>{{ __('attachment.text_mouse_over_here')}}</i></span>
    @endif
    </div>
    </form>
@endif
</div>
</body>
</html>

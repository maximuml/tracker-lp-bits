@props(['msgId', 'canEdit' => false, 'canDelete' => false])
<span class="shout-actions">@if ($canEdit) <button type="button" class="nx-link-btn shout-action-edit" data-shout-edit="{{ $msgId }}" title="{{ __('shoutbox.title_edit_shout') }}">[{{ __('shoutbox.text_edit') }}]</button>@endif
@if ($canDelete) <button type="button" class="nx-link-btn shout-action-del" data-shout-del="{{ $msgId }}" title="{{ __('shoutbox.title_delete_shout') }}">[{{ __('shoutbox.text_del') }}]</button>@endif</span>

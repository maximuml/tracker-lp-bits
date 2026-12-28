<form id="compose" enctype="multipart/form-data" action="/takeupload" method="post" name="upload" data-draft-key="nx-upload-draft:{{ $vm->userId }}">
    @csrf
    @if (count($vm->uploadErrorList) > 0)
        <x-alert type="error" :title="__('upload.error_summary')">
            <ul>
                @foreach ($vm->uploadErrorList as $uploadError)
                    <li>@if ($uploadError['anchor'] !== null)<a href="{{ $uploadError['anchor'] }}">{{ $uploadError['message'] }}</a>@else{{ $uploadError['message'] }}@endif</li>
                @endforeach
            </ul>
        </x-alert>
    @endif
    <div class="nx-setcards nx-upload">
        <section class="nx-ucard nx-setcard nx-setcard--wide" aria-labelledby="upl-sec-file">
            <h2 class="nx-setcard__title" id="upl-sec-file">{{ __('upload.section_file') }}</h2>
            <div class="nx-setrow">
                <span class="nx-setrow__label" id="upl-announce-label">{{ __('upload.row_announce_url') }}</span>
                <div class="nx-setrow__control" aria-labelledby="upl-announce-label">
                    <span class="nx-copyfield">
                        <input type="text" class="nx-copyfield__input" id="announce-url" readonly value="{{ $vm->trackerUrl }}" aria-label="{{ __('upload.row_announce_url') }}" />
                        <button type="button" class="nx-postbtn" data-copy="#announce-url" data-copy-done="{{ __('functions.text_copied') }}">{{ __('functions.text_copy') }}</button>
                    </span>
                    @unless ($vm->torrentDirWritable)
                        <div class="nx-field__error" role="alert"><b>{{ __('upload.attention') }}</b>{{ __('upload.dir_not_writable') }}</div>
                    @endunless
                    @if (empty($max_torrent_size))
                        <div class="nx-field__error" role="alert"><b>{{ __('upload.attention') }}</b>{{ __('upload.max_size_not_set') }}</div>
                    @endif
                </div>
            </div>
            <div class="nx-setrow">
                <label class="nx-setrow__label" for="torrent">{{ __('upload.row_torrent_file') }}<span class="text-nxm-danger">*</span></label>
                <div class="nx-setrow__control">
                    <input type="file" class="file" id="torrent" name="file" aria-label="{{ __('upload.row_torrent_file') }}" required @error('file') aria-invalid="true" aria-describedby="file-error"@enderror />
                    @error('file')<div class="nx-field__error" id="file-error" role="alert">{{ $message }}</div>@enderror
                    @if ($errors->any())
                        <div class="nx-field__help">{{ __('upload.reselect_file_note') }}</div>
                    @endif
                </div>
            </div>
            @if (($altname_main ?? '') === 'yes')
                <div class="nx-setrow">
                    <span class="nx-setrow__label" id="upl-name-label">{{ __('upload.row_torrent_name') }}</span>
                    <div class="nx-setrow__control">
                        <div class="nx-up__pair">
                            <div class="nx-up__pair-field">
                                <label for="name"><b>{{ __('upload.text_english_title') }}</b></label>
                                <input type="text" id="name" name="name" aria-label="{{ __('upload.text_english_title') }}" value="{{ old('name') }}"@error('name') aria-invalid="true" aria-describedby="name-error"@enderror />
                            </div>
                            <div class="nx-up__pair-field">
                                <label for="cnname"><b>{{ __('upload.text_chinese_title') }}</b></label>
                                <input type="text" id="cnname" name="cnname" aria-label="{{ __('upload.text_chinese_title') }}" value="{{ old('cnname') }}"@error('cnname') aria-invalid="true" aria-describedby="cnname-error"@enderror>
                            </div>
                        </div>
                        <p class="nx-field__help">{{ __('upload.text_titles_note') }}</p>
                        @error('name')<div class="nx-field__error" id="name-error" role="alert">{{ $message }}</div>@enderror
                        @error('cnname')<div class="nx-field__error" id="cnname-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                </div>
            @else
                <div class="nx-setrow">
                    <label class="nx-setrow__label" for="name">{{ __('upload.row_torrent_name') }}</label>
                    <div class="nx-setrow__control">
                        <livewire:setlist-lookup :name="$vm->nameValue ?? ''" :invalid="$vm->nameInvalid ?? false" />
                        @error('name')<div class="nx-field__error" id="name-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                </div>
            @endif
            @if ($vm->priceEnabled ?? false)
                <div class="nx-setrow">
                    <label class="nx-setrow__label" for="price">{{ $vm->priceLabel }}</label>
                    <div class="nx-setrow__control">
                        <input type="number" min="0" id="price" name="price" value="{{ $vm->priceValue ?? '' }}" placeholder="{{ $vm->pricePlaceholder ?? '' }}"@if($vm->priceInvalid ?? false) aria-invalid="true" aria-describedby="price-error"@endif />
                        <p class="nx-field__help">{{ $vm->priceHelp ?? '' }}</p>
                        @error('price')<div class="nx-field__error" id="price-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                </div>
            @endif
        </section>

        <section class="nx-ucard nx-setcard nx-setcard--wide" aria-labelledby="upl-sec-descr">
            <h2 class="nx-setcard__title" id="upl-sec-descr">{{ __('upload.section_description') }}<span class="text-nxm-danger">*</span></h2>
            <livewire:bbcode-editor form="upload" text="descr" :content="$vm->descrContent ?? ''" :invalid="$vm->descrInvalid ?? false" described-by="descr-error" :label="__('upload.section_description')" :compact="true" :required="true" />
            @error('descr')<div class="nx-field__error" id="descr-error" role="alert">{{ $message }}</div>@enderror
            <div role="status">
                <p class="nx-upload__draft" id="descr-draft" hidden>{{ __('upload.draft_restored') }} <button type="button" class="nx-postbtn" id="descr-draft-discard">{{ __('upload.draft_discard') }}</button></p>
            </div>
        </section>

        <section class="nx-ucard nx-setcard nx-setcard--wide" aria-labelledby="upl-sec-media">
            <h2 class="nx-setcard__title" id="upl-sec-media">{{ __('upload.section_media') }}</h2>
            <div class="nx-setrow">
                <label class="nx-setrow__label" for="browsecat">{{ __('upload.row_type') }}<span class="text-nxm-danger">*</span></label>
                <div class="nx-setrow__control">
                    <select name="type" id="browsecat" data-mode="{{ $browsecatmode }}" aria-label="{{ __('upload.row_type') }}" required @error('type') aria-invalid="true" aria-describedby="type-error"@enderror>
                        <option value="0">{{ __('upload.select_choose_one') }}</option>
                        @foreach ($vm->cats as $row)
                            <option value="{{ $row['id'] }}"@selected((string) old('type', '') === (string) $row['id'])>{{ $row['name'] }}</option>
                        @endforeach
                    </select>
                    @error('type')<div class="nx-field__error" id="type-error" role="alert">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="nx-grouprow nx-setrows" id="browsecat_section" data-mode="{{ $browsecatmode }}">
                <div class="nx-setrow nx-grouprow" relation="{{ 'mode_'.$browsecatmode }}">
                    <span class="nx-setrow__label" id="upl-quality-label">{{ __('upload.row_quality') }}</span>
                    <div class="nx-setrow__control" aria-labelledby="upl-quality-label">
                        {{ $vm->taxonomySelectHtml ?? '' }}
                        @foreach ($errors->keys() as $errorKey)
                            @if (str_ends_with((string) $errorKey, '_sel'))
                                @foreach ($errors->get($errorKey) as $errorMessage)
                                    <div class="nx-field__error" role="alert">{{ $errorMessage }}</div>
                                @endforeach
                            @endif
                        @endforeach
                    </div>
                </div>
                {{ $vm->customFieldsHtml ?? '' }}
                {{ $vm->hitAndRunHtml ?? '' }}
                @error('hr')<div class="nx-field__error" id="hr-error" role="alert">{{ $message }}</div>@enderror
                <div class="nx-setrow nx-grouprow" relation="{{ 'mode_'.$browsecatmode }}">
                    <span class="nx-setrow__label" id="upl-tags-label">{{ __('functions.text_tags') }}</span>
                    <div class="nx-setrow__control" aria-labelledby="upl-tags-label">
                        {{ $vm->tagsHtml ?? '' }}
                        @error('tags')<div class="nx-field__error" id="tags-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                </div>
            </div>
            @if ($vm->enableTechnicalInfo)
                <div class="nx-setrow">
                    <label class="nx-setrow__label" for="technical_info">{{ __('functions.text_technical_info') }}</label>
                    <div class="nx-setrow__control">
                        <textarea name="technical_info" id="technical_info" rows="8" aria-label="{{ __('functions.text_technical_info') }}"@error('technical_info') aria-invalid="true" aria-describedby="technical_info-error"@enderror>{{ old('technical_info') }}</textarea>
                        <p class="nx-field__help"><b>&middot;</b> {{ __('functions.text_technical_info_help_text') }} <b><a href="https://mediaarea.net/en/MediaInfo" target='_blank' rel="noopener">{{ __('functions.text_technical_info_help_link_mediainfo') }}</a></b>{{ __('functions.text_technical_info_help_text_one_end') }}<br /><b>&middot;</b> {{ __('functions.text_technical_info_help_text_two') }} <b><a href="https://github.com/UniqProject/BDInfo" target='_blank' rel="noopener">{{ __('functions.text_technical_info_help_link_bdinfo') }}</a></b>{{ __('functions.text_technical_info_help_text_two_end') }}</p>
                        @error('technical_info')<div class="nx-field__error" id="technical_info-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                </div>
            @endif
        </section>

        @if ($vm->hasPublishSection())
        <section class="nx-ucard nx-setcard nx-setcard--wide" aria-labelledby="upl-sec-publish">
            <h2 class="nx-setcard__title" id="upl-sec-publish">{{ __('upload.section_publish') }}</h2>
            @if (! empty($vm->offerRows))
                <div class="nx-setrow">
                    <label class="nx-setrow__label" for="offer">{{ __('upload.row_your_offer') }}@if (! $vm->uploadFreely)<span class="text-nxm-danger">*</span>@endif</label>
                    <div class="nx-setrow__control">
                        <select name="offer" id="offer" data-overwrite-confirm="{{ __('upload.text_overwrite_offer_confirm') }}"@error('offer') aria-invalid="true" aria-describedby="offer-error"@enderror>
                            <option value="0">{{ __('upload.select_choose_one') }}</option>
                            @foreach ($vm->offerRows as $offerrow)
                                <option value="{{ (int) $offerrow['id'] }}"@selected((string) old('offer', '0') === (string) $offerrow['id'])>{{ $offerrow['name'] }}</option>
                            @endforeach
                        </select>
                        <p class="nx-field__help">{{ __('upload.text_please_select_offer') }}</p>
                        @error('offer')<div class="nx-field__error" id="offer-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                </div>
            @endif
            @if ($vm->pickEnabled ?? false)
                <div class="nx-setrow" role="group" aria-labelledby="upl-g-pick">
                    <span class="nx-setrow__label" id="upl-g-pick">{{ __('edit.row_pick') }}</span>
                    <div class="nx-setrow__control">
                        <div class="nx-up__pair">
                            <div class="nx-up__pair-field">
                                <label for="pos_state"><b>{{ __('edit.row_torrent_position') }}</b></label>
                                <select name="pos_state" id="pos_state" aria-label="{{ __('edit.row_pick') }}"@if($vm->posStateInvalid ?? false) aria-invalid="true" aria-describedby="pos_state-error"@endif>@foreach($vm->posStates as $posKey => $posState)<option value="{{ $posKey }}"@if((string) $posKey === (string) $vm->posStateOld) selected @endif>{{ $posState['text'] }}</option>@endforeach</select>
                            </div>
                            <div class="nx-up__pair-field">
                                @include('components.datetime-input', ['label' => new \Illuminate\Support\HtmlString(App\Support\Locale::trans('label.deadline', [], null)), 'name' => 'pos_state_until', 'value' => $vm->posStateUntil ?? ''])
                            </div>
                        </div>
                        @error('pos_state')<div class="nx-field__error" id="pos_state-error" role="alert">{{ $message }}</div>@enderror
                        @error('pos_state_until')<div class="nx-field__error" id="pos_state_until-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                </div>
            @endif
            @if ($vm->canBeAnonymous)
                <div class="nx-setrow">
                    <span class="nx-setrow__label" id="upl-uplver-label">{{ __('upload.row_show_uploader') }}</span>
                    <div class="nx-setrow__control">
                        <label for="uplver">
                            <input type="checkbox" id="uplver" name="uplver" value="yes" aria-label="{{ __('upload.row_show_uploader') }}"@checked(old('uplver') === 'yes')@error('uplver') aria-invalid="true" aria-describedby="uplver-error"@enderror />
                            {{ __('upload.checkbox_hide_uploader_note') }}
                        </label>
                        @error('uplver')<div class="nx-field__error" id="uplver-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                </div>
            @endif
        </section>
        @endif
        @error('upload')<div class="nx-field__error" role="alert">{{ $message }}</div>@enderror
    </div>
    <div class="nx-upload__submit"><button type="submit" id="qr" class="nx-btn nx-btn--primary" data-processing-label="{{ __('upload.submit_processing') }}"><span class="nx-upload__btn-text">{{ __('upload.submit_upload') }}</span></button></div>
</form>
<script src="{{ \App\Support\AssetAppender::versionedSrc('js/upload.js') }}" type="text/javascript"></script>

<section class="ltd-form-section"><h2 class="ltd-form-section__title">{{ __('School details') }}</h2>
<div class="row">
@foreach(['name' => 'School name', 'address' => 'Address', 'phone' => 'Phone', 'email' => 'School email'] as $field => $label)
    <div class="col-md-6 form-group">
        <label for="school-{{ $field }}" class="ltd-field-label">{{ __($label) }} @if($field === 'name')<span class="ltd-required">*</span>@endif</label>
        <input id="school-{{ $field }}" class="form-control" name="{{ $field }}" type="{{ $field === 'email' ? 'email' : 'text' }}"
            maxlength="{{ $field === 'name' ? 160 : ($field === 'phone' ? 30 : 255) }}"
            value="{{ old($field, $school?->$field) }}" @required($field === 'name')>
    </div>
@endforeach
    <div class="col-md-6 form-group">
        <label for="school-class-seats" class="ltd-field-label">{{ __('Seats per class') }}</label>
        <input id="school-class-seats" class="form-control" type="number" step="1" min="1" max="100" name="class_seats" value="{{ old('class_seats', $school->class_seats ?? '') }}">
        <label class="ltd-field-help"><input type="checkbox" name="confirm_shrink" value="1" @checked(old('confirm_shrink'))> {{ __('Apply seats, class hours, breaks, or package price changes even if future package appointments fall outside the new rules.') }}</label>
        <span class="ltd-field-help">{{ __('How many learners can book the same class time. Capped by the instructor/vehicle pairs available; the school page shows the effective seats. Leave blank to use instructor/vehicle availability.') }}</span>
    </div>
</div></section>
<section class="ltd-form-section"><h2 class="ltd-form-section__title">{{ __('Listing source') }}</h2>
<span class="ltd-field-help">{{ __('Where these school details came from and when they were last checked. Shown on the public listing; leave blank if not recorded yet.') }}</span>
<div class="row">
    <div class="col-md-6 form-group"><label for="school-source-name" class="ltd-field-label">{{ __('Source name') }}</label><input id="school-source-name" class="form-control" name="source_name" maxlength="160" value="{{ old('source_name', $school?->source_name) }}"></div>
    <div class="col-md-6 form-group"><label for="school-source-url" class="ltd-field-label">{{ __('Source link') }}</label><input id="school-source-url" class="form-control" type="url" name="source_url" maxlength="2048" value="{{ old('source_url', $school?->source_url) }}" placeholder="https://..."></div>
    <div class="col-md-6 form-group"><label for="school-last-verified" class="ltd-field-label">{{ __('Last verified date') }}</label><input id="school-last-verified" class="form-control" type="date" name="last_verified_at" value="{{ old('last_verified_at', $school?->last_verified_at?->format('Y-m-d')) }}"></div>
</div></section>
<section class="ltd-form-section"><h2 class="ltd-form-section__title">{{ __('Map location') }}</h2>
<span class="ltd-field-help">{{ __('Enter both coordinates to show an approved school on the public map. Leave both blank if its location is not confirmed.') }}</span>
<div class="row">
    @foreach(['latitude' => 'Latitude', 'longitude' => 'Longitude'] as $field => $label)
        <div class="col-md-6 form-group">
            <label for="school-{{ $field }}" class="ltd-field-label">{{ __($label) }}</label>
            <input id="school-{{ $field }}" class="form-control" type="number" step="0.0000001" min="{{ $field === 'latitude' ? -90 : -180 }}" max="{{ $field === 'latitude' ? 90 : 180 }}" name="{{ $field }}" value="{{ old($field, $school?->$field) }}">
        </div>
    @endforeach
</div>
<span class="ltd-field-help">{{ __('Approved school names, addresses, phone numbers and map locations are public. Owner and member details remain private.') }}</span></section>
<section class="ltd-form-section"><h2 class="ltd-form-section__title">{{ __('School logo and photos') }}</h2>
<span class="ltd-field-help">{{ __('The logo and gallery show on the public school listing once the school is approved. Images: JPEG, PNG or WebP, up to :imageLimit MB each. Videos: MP4 or WebM, up to :videoLimit MB each. At most :max gallery items per school.', ['imageLimit' => (int) (\App\Models\AppSetting::imageLimitKb() / 1024), 'videoLimit' => (int) (\App\Models\AppSetting::videoLimitKb() / 1024), 'max' => \App\Support\SchoolMedia::GALLERY_MAX_ITEMS]) }}</span>
<div class="form-group"><x-upload-field name="logo" id="school-logo" :label="__('Logo (optional)')" accept="image/jpeg,image/png,image/webp" :max-size-kb="\App\Models\AppSetting::imageLimitKb()" /></div>
<div class="form-group"><x-upload-field name="gallery_images[]" id="school-gallery-images" :label="__('Gallery photos (optional)')" accept="image/jpeg,image/png,image/webp" multiple :max-size-kb="\App\Models\AppSetting::imageLimitKb()" /></div>
<div class="form-group mb-0"><x-upload-field name="gallery_videos[]" id="school-gallery-videos" :label="__('Gallery videos (optional)')" accept="video/mp4,video/webm" multiple :max-size-kb="\App\Models\AppSetting::videoLimitKb()" /></div></section>
<section class="ltd-form-section"><h2 class="ltd-form-section__title">{{ __('Class package prices') }}</h2>
<span class="ltd-field-help">{{ __('Set by the school, in rupees. Enter 0 for a free package. Leave blank if the package is not offered.') }}</span>
<div class="row">
    @foreach([14, 30] as $packageDays)
        <div class="col-md-6 form-group">
            <label for="school-package-{{ $packageDays }}-price" class="ltd-field-label">{{ __(':days-day package price (Rs)', ['days' => $packageDays]) }}</label>
            <input id="school-package-{{ $packageDays }}-price" class="form-control" type="number" step="1" min="0" name="package_{{ $packageDays }}_price_rs" value="{{ old('package_'.$packageDays.'_price_rs', isset($school) && $school?->packagePricePaisa($packageDays) !== null ? intdiv($school->packagePricePaisa($packageDays), 100) : '') }}">
        </div>
    @endforeach
</div></section>
<section class="ltd-form-section"><h2 class="ltd-form-section__title">{{ __('Class hours') }}</h2>
<span class="ltd-field-help">{{ __('Set the start and end time and any breaks; bookable class slots are worked out from these and the registered vehicles. Leave blank for 06:00-19:00 with no breaks.') }}</span>
<div class="row">
    <div class="col-md-6 form-group">
        <label for="school-class-start" class="ltd-field-label">{{ __('Class start time') }}</label>
        <input id="school-class-start" class="form-control" type="time" step="1800" name="class_start_time" value="{{ old('class_start_time', $school->class_start_time ?? '') }}">
    </div>
    <div class="col-md-6 form-group">
        <label for="school-class-end" class="ltd-field-label">{{ __('Class end time') }}</label>
        <input id="school-class-end" class="form-control" type="time" step="1800" name="class_end_time" value="{{ old('class_end_time', $school->class_end_time ?? '') }}">
    </div>
    <div class="col-md-6 form-group">
        <label for="school-class-breaks" class="ltd-field-label">{{ __('Breaks (one per line, HH:MM-HH:MM)') }}</label>
        <textarea id="school-class-breaks" class="form-control" name="class_breaks_text" rows="2" placeholder="13:00-14:00">{{ old('class_breaks_text', isset($school) && $school ? $school->classBreaksText() : '') }}</textarea>
    </div>
</div></section>

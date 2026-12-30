<form method="post" action="{{ route('learn.instructor.lessons.store') }}" class="stack" data-edit-form>@csrf
    <label>{{ __('Car') }}<select name="lesson_vehicle_id">@foreach($vehicles as $vehicle)<option value="{{ $vehicle->id }}" @selected(old('lesson_vehicle_id', $initialCar ?? null) == $vehicle->id)>{{ $vehicle->name }} · {{ $vehicle->registration }}</option>@endforeach</select></label>
    <label>{{ __('Start (Nepal time)') }}<input name="starts_at" type="datetime-local" value="{{ old('starts_at', $initialSlot ?? null) }}" required></label>
    <label>{{ __('Duration in minutes') }}<input name="duration" type="number" min="15" max="180" value="{{ old('duration', 60) }}" required></label>
    <label>{{ __('Price (NPR)') }}<input name="price_npr" type="number" min="0" max="100000" value="{{ old('price_npr') }}" required></label>
    <label>{{ __('Meeting point') }}<input name="meeting_point" maxlength="255" value="{{ old('meeting_point') }}" required></label>
    <button class="button">{{ __('Publish lesson') }}</button>
</form>

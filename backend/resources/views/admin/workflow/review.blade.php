@extends('admin.layout.master')
@section('title','Review Operations')
@section('content')
<div class="ltd-panel"><h1>Review operations</h1><p>Select up to 25 items. Publishing remains an individual review action. Keyboard: press j or k to move between items, x to select the focused item.</p>
@if($type==='government' && $screeningCounts)@include('admin.crud.notices.screening-counts')@endif
<nav class="mb-3" aria-label="Review type">@foreach(['learning'=>'Learning content','government'=>'Government imports','notices'=>'Published notices'] as $key=>$label)<a class="btn btn-outline-secondary" href="{{ route('reviewOperations',['type'=>$key]) }}">{{ $label }}</a> @endforeach</nav>
<form method="POST" action="{{ route('reviewOperations.update') }}">@csrf<input type="hidden" name="type" value="{{ $type }}">
<div class="table-responsive" tabindex="0" role="region" aria-label="Review queue items table"><table class="table"><thead><tr><th scope="col"><label class="mb-0"><input type="checkbox" id="select-all-items"> Select</label></th><th scope="col">Item</th>@if($type!=='notices')<th scope="col">AI screening</th>@endif<th scope="col">Assigned admin</th></tr></thead><tbody>@forelse ($items as $item)<tr><td><input type="checkbox" name="ids[]" value="{{ $item->id }}" aria-label="Select item {{ $item->id }}: {{ $item->title }}"></td><td><a href="{{ $type==='learning' ? route('learningContent.show',$item) : ($type==='notices' ? route('editNotice',$item) : route('governmentNotices')) }}">#{{ $item->id }} {{ $item->title }}</a></td>@if($type!=='notices')<td>{{ $item->ai_status ?? '—' }}@if($item->ai_status==='Failed' && $item->ai_report && str_contains($item->ai_report,'Technical detail: '))<div class="small text-muted">{{ \Illuminate\Support\Str::limit(\Illuminate\Support\Str::after($item->ai_report,'Technical detail: '),160) }}</div>@endif</td>@endif<td>{{ $admins->firstWhere('id',$item->assigned_to)?->name ?? 'Unassigned' }}</td></tr>@empty<tr><td colspan="4" class="text-muted text-center">Nothing is waiting in this queue.</td></tr>@endforelse</tbody></table></div>
<label for="bulk-action">Action</label><select id="bulk-action" name="action" class="form-control mb-2">@if($type==='notices')<option value="archive">Archive</option>@else<option value="claim">Mark as being reviewed by me</option><option value="release">Release my assignment</option>@if(auth()->user()->is_seed_admin)<option value="assign">Assign to admin</option>@endif<option value="reject">Reject</option>@if($type==='learning')<option value="category">Set licence category</option>@endif @endif</select>
@if($type!=='notices')@if(auth()->user()->is_seed_admin)<label for="assigned-admin">Admin (for assignment)</label><select id="assigned-admin" name="admin_id" class="form-control"><option value="">Choose admin</option>@foreach($admins as $admin)<option value="{{ $admin->id }}">{{ $admin->name }}</option>@endforeach</select>@endif
@if($type==='learning')<label for="bulk-category">Licence category (for category action)</label><select id="bulk-category" name="category" class="form-control"><option value="">Choose category</option>@foreach(['A/K','B','All','Other','Unknown'] as $category)<option>{{ $category }}</option>@endforeach</select>@endif
<label for="bulk-reason">Reason (required for rejection)</label><textarea id="bulk-reason" name="reason" class="form-control" maxlength="1000"></textarea>@endif
<p class="text-muted" id="selected-count" role="status">0 selected</p><label class="my-3"><input type="checkbox" name="confirmed" value="1" required> I checked the selected items and confirm this action.</label> <button class="btn btn-primary">Apply to selected items</button></form>{{ $items->links() }}</div>
<script>
(function(){var boxes=[].slice.call(document.querySelectorAll('input[name="ids[]"]'));var all=document.getElementById('select-all-items');var count=document.getElementById('selected-count');
function refresh(){var n=boxes.filter(function(b){return b.checked}).length;count.textContent=n+' selected';if(all){all.checked=n>0&&n===boxes.length;all.indeterminate=n>0&&n<boxes.length}}
boxes.forEach(function(b){b.addEventListener('change',refresh)});
if(all)all.addEventListener('change',function(){boxes.forEach(function(b){b.checked=all.checked});refresh()});
document.addEventListener('keydown',function(e){if(e.metaKey||e.ctrlKey||e.altKey)return;var t=e.target;if(t&&(t.tagName==='TEXTAREA'||t.tagName==='SELECT'||(t.tagName==='INPUT'&&t.type==='text')))return;
var i=boxes.indexOf(document.activeElement);
if(e.key==='j'||e.key==='k'){e.preventDefault();var next=e.key==='j'?Math.min(i+1,boxes.length-1):Math.max(i-1,0);if(boxes[next])boxes[next].focus()}
else if(e.key==='x'&&i>=0){e.preventDefault();boxes[i].checked=!boxes[i].checked;refresh()}});
refresh()})();
</script>
@endsection

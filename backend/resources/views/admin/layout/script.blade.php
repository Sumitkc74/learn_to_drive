<!-- jQuery -->
<script src="{{ asset('plugins/jquery/jquery.min.js')}}"></script>
<!-- Bootstrap 4 -->
<script src="{{ asset('plugins/bootstrap/js/bootstrap.bundle.min.js')}}"></script>
{{-- ChartJS only where a chart is drawn: the analytics signups
     chart (its init script is pushed to the stack after this file,
     so load order is unchanged). --}}
@if(request()->routeIs('adminAnalytics'))
<script src="{{ asset('plugins/chart.js/Chart.min.js')}}"></script>
@endif
{{-- Removed from every admin page (AdminDashboardPerformanceTest
     guards this): jQuery UI, sparkline, jqvmap (+ USA map), jquery-knob,
     moment, daterangepicker, tempusdominus, summernote and
     overlayScrollbars — no admin view or script calls any of them —
     and AdminLTE's app JS, whose only widget in use was the header
     fullscreen toggle (now a few lines of native code in master).
     Together they were ~830 KB of JS parsed on every admin page. --}}
<!-- Start Toaster and Sweetalert -->
<script src="{{ asset('plugins/toastr/toastr.min.js')}}"></script>
<script src="{{ asset('plugins/sweetalert2/sweetalert2.min.js')}}"></script>

{{-- No @vite bundle in admin: it shipped a second Bootstrap
     (v5 CSS+JS, ~320 KB) plus axios on every admin page, while
     admin views use Bootstrap 4 (AdminLTE CSS + plugins/bootstrap
     JS above: data-toggle/data-dismiss, form-group, mr-*/badge-*).
     Audit found no BS5-only classes, no data-bs-* components and
     no axios use in admin views/scripts. The Vite bundle stays on
     layouts/app (home, password reset). Guarded by
     AdminDashboardPerformanceTest. --}}

<script>
    @if (Session::has('message'))
    var type="{{Session::get('alert-type','info')}}"
    switch(type){
        case 'info':
            toastr.info("{{ Session::get('message') }}");
            break;
        case 'success':
            toastr.success("{{ Session::get('message') }}");
            break;
        case 'warning':
            toastr.warning("{{ Session::get('message') }}");
            break;
        case 'error':
            toastr.info("{{ Session::get('message') }}");
            break;
    }
    @endif
</script>

<script>
    $(document).on("click", "#delete", function(e){
        e.preventDefault();
        var link = $(this).attr("href");
        Swal.fire({
            title: "Are you sure you want to delete?",
            text: "Once deleted, the record cannot be recovered!",
            icon: "warning",
            showCancelButton: true,
            confirmButtonText: "Delete",
        })
        .then((result) => {
            if(result.isConfirmed){
                window.location.href =link;
            }
        })
    })
</script>

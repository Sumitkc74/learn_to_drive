
  <!-- Font Awesome -->
  <link rel="stylesheet" href="{{ asset('plugins/fontawesome-free/css/all.min.css')}}">
  <!-- Theme style (AdminLTE, includes Bootstrap 4) -->
  <link rel="stylesheet" href="{{ asset('dist/css/adminlte.min.css')}}">
  <!-- Toaster Notifications -->
  <link rel="stylesheet" href="{{ asset('plugins/toastr/toastr.min.css')}}">
  {{-- Removed from every admin page (AdminDashboardPerformanceTest
       guards this): tempusdominus, icheck-bootstrap, jqvmap,
       overlayScrollbars, daterangepicker and summernote stylesheets.
       No admin view or script uses those plugins; they were AdminLTE
       demo leftovers costing ~72 KB of CSS per page. --}}

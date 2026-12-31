
  <!-- Font Awesome -->
  <link rel="stylesheet" href="{{ asset('plugins/fontawesome-free/css/all.min.css')}}">
  <!-- Theme style (AdminLTE incl. Bootstrap 4, trimmed to the
       components admin uses: 1.4 MB -> ~390 KB. Regenerate with
       scripts/trim-adminlte-css.py after adding new component classes.) -->
  <link rel="stylesheet" href="{{ asset('dist/css/adminlte.trim.min.css')}}">
  <!-- Toaster Notifications -->
  <link rel="stylesheet" href="{{ asset('plugins/toastr/toastr.min.css')}}">
  {{-- Removed from every admin page (AdminDashboardPerformanceTest
       guards this): tempusdominus, icheck-bootstrap, jqvmap,
       overlayScrollbars, daterangepicker and summernote stylesheets.
       No admin view or script uses those plugins; they were AdminLTE
       demo leftovers costing ~72 KB of CSS per page. --}}

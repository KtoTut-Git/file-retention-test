<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title') - {{ config('app.name') }}</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css"
          integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.2/font/bootstrap-icons.min.css"
          integrity="sha384-nWN3KqaaVcbEsCjLSV+2jMjh62Iny/+mN3srM8TZeM8N6aj7eDl5wwYggjAJ4/sJ" crossorigin="anonymous">
    <style>
        /* File names: at most two lines; long unbreakable words wrap only where they do not fit (no break-all). */
        .name-clamp {
            display: -webkit-box;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 2;
            line-clamp: 2;
            overflow: hidden;
            overflow-wrap: anywhere;
        }
    </style>
    @stack('styles')
</head>
<body class="bg-light">
<nav class="navbar navbar-expand bg-body border-bottom mb-4">
    <div class="container">
        <span class="navbar-brand">{{ config('app.name') }}</span>
        <div class="navbar-nav">
            <a class="nav-link @if(request()->routeIs('files.create')) active @endif" href="{{ route('files.create') }}">Upload</a>
            @if(Route::has('files.index'))
                <a class="nav-link @if(request()->routeIs('files.index')) active @endif" href="{{ route('files.index') }}">Files</a>
            @endif
        </div>
    </div>
</nav>
<main class="container">
    @yield('content')
</main>
<script src="https://cdn.jsdelivr.net/npm/jquery@4.1.0/dist/jquery.min.js"
        integrity="sha384-UGSi5euAzE1p4sK41+yKs3vtdPcidmaW6fY2NUITZkjIPyMVUUYB/BV4A5Oa8uu2" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-WyOxWvTyr1QaMPfiPJSv76iReVthorl5uWlFtZPyK0IEB0hGzo9y5Bp9mYanr8Bu" crossorigin="anonymous"></script>
<script>
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') } });
</script>
<script src="{{ asset('js/time.js') }}"></script>
@stack('scripts')
</body>
</html>

{{-- First-visit language choice. Rendered only when the visitor has no
     saved language yet (no learner_locale cookie and none in session);
     choosing posts to the existing language route, which remembers it
     in session + a year-long cookie, and dismissing remembers the
     current language the same way, so returning visitors never see it.
     The heading and buttons are bilingual on purpose: a first-time
     visitor may not read the language the page happened to load in. --}}
<section class="language-choice" data-language-choice aria-label="{{ __('Choose your language') }} / आफ्नो भाषा छान्नुहोस्">
    <p class="language-choice-text"><strong lang="en">Choose your language</strong> <span aria-hidden="true">·</span> <strong lang="ne">आफ्नो भाषा छान्नुहोस्</strong></p>
    <form class="language-choice-options" method="post" action="{{ route('learn.language') }}">
        @csrf
        <input type="hidden" name="return_to" value="{{ request()->getRequestUri() }}">
        <button type="submit" name="locale" value="en" lang="en">English</button>
        <button type="submit" name="locale" value="ne" lang="ne">नेपाली</button>
    </form>
    <button type="button" class="language-choice-dismiss" data-language-choice-dismiss data-locale="{{ app()->getLocale() }}" aria-label="{{ __('Dismiss') }} / बन्द गर्नुहोस्">@include('learner.icon', ['icon' => 'close'])</button>
</section>
<script>
(function () {
    var banner = document.querySelector('[data-language-choice]');
    if (!banner) return;
    try {
        if (localStorage.getItem('learner-language-choice') === 'done') { banner.remove(); return; }
    } catch (e) { /* storage unavailable: the cookie below still remembers */ }
    banner.querySelector('[data-language-choice-dismiss]').addEventListener('click', function () {
        // Remember the language already on screen through the same
        // route the buttons use, so the session and the (encrypted)
        // learner_locale cookie are set exactly as for a header-switch
        // choice and this never shows again. A plain JS-set cookie
        // would not survive Laravel's cookie decryption.
        var form = banner.querySelector('form');
        var data = new FormData();
        data.append('_token', form.querySelector('input[name="_token"]').value);
        data.append('locale', this.dataset.locale);
        data.append('return_to', form.querySelector('input[name="return_to"]').value);
        fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin' }).catch(function () {});
        try { localStorage.setItem('learner-language-choice', 'done'); } catch (e) {}
        banner.remove();
    });
    banner.querySelector('form').addEventListener('submit', function () {
        try { localStorage.setItem('learner-language-choice', 'done'); } catch (e) {}
    });
})();
</script>

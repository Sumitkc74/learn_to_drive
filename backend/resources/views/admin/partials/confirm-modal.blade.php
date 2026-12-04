{{-- Shared in-page confirmation modal for admin actions. Forms or submit
     buttons carry data-confirm="message"; confirm-modal.js intercepts the
     submit, shows this dialog, and only submits after Confirm is clicked.
     Replaces the browser's native confirm() popup. --}}
<dialog id="ltd-confirm-modal" class="ltd-confirm-modal" aria-labelledby="ltd-confirm-message">
    <p id="ltd-confirm-message" class="ltd-confirm-modal__message"></p>
    <div class="ltd-confirm-modal__actions">
        <button type="button" class="btn btn-secondary" data-confirm-cancel>{{ __('Cancel') }}</button>
        <button type="button" class="btn btn-danger" data-confirm-accept data-default-label="{{ __('Confirm') }}">{{ __('Confirm') }}</button>
    </div>
</dialog>

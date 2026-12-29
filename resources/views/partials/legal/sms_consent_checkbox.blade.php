{{-- Optional SMS opt-in for text-message registration (client request, 30 Dec 2026).
     Keep it UNTICKED by default and NOT required: SMS consent must never be a condition
     of sending the form. Used on Contact Us, the FAQ contact form and Get a Quote.
     The answer is reported in the staff notification emails (FrontendController). --}}
<div class="ht-sms-consent" style="margin:2px 0 18px;">
    <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;margin:0;font-size:13px;font-weight:400;line-height:1.55;color:#555;text-align:left;">
        <input type="checkbox" name="sms_consent" value="1" style="flex-shrink:0;width:16px;height:16px;margin-top:3px;" @checked(old('sms_consent') === '1')>
        <span>By providing a telephone number and submitting this form you are consenting to be contacted by SMS text message from Hello Transport. Type of messages will include notifications, reminders, etc. Message &amp; data rates may apply. Message frequency may vary. <a href="{{ url('/Privacy-Policy') }}" target="_blank" rel="noopener" style="color:inherit;text-decoration:underline;">Privacy Policy</a> and <a href="{{ url('/terms-conditions') }}" target="_blank" rel="noopener" style="color:inherit;text-decoration:underline;">Terms and Conditions</a>. Reply HELP for more information. You can reply STOP to opt-out of further messaging.</span>
    </label>
</div>

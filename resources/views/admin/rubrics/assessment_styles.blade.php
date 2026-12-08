<style>
.vendor-assessment{color:#252839;min-width:0}
.vendor-assessment .assessment-heading,.vendor-assessment .assessment-review-heading,.vendor-assessment .assessment-stage-heading{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}
.vendor-assessment .assessment-heading{margin:20px 0}
.vendor-assessment .assessment-heading h1{font-size:26px!important;margin:6px 0;overflow-wrap:anywhere}
.vendor-assessment .assessment-heading p,.vendor-assessment .assessment-review-heading p{color:#697386;margin:4px 0}
.assessment-eyebrow{color:#6554cf;font-size:13px;font-weight:600}
.assessment-status{display:inline-block;padding:6px 12px;border-radius:6px;font-size:13px;font-weight:600;background:#f0f0fa;color:#565276}
.assessment-status--approved{background:#e7f5ed;color:#237347}.assessment-status--rejected{background:#fcebed;color:#a52b40}
.assessment-overview{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px;padding:20px 24px;background:white;border:1px solid #e2e5ef;border-radius:10px;margin-bottom:16px}
.assessment-overview span{display:block;color:#697386;font-size:13px;margin-bottom:6px}.assessment-overview strong{font-size:15px}
.assessment-share{margin-bottom:26px}.assessment-share summary{cursor:pointer;color:#6554cf;font-weight:600}
.assessment-stage{margin-bottom:24px}.assessment-stage-heading{margin-bottom:12px}.vendor-assessment .assessment-stage-heading h2{font-size:18px!important;margin:0}.assessment-stage-heading>span{color:#697386;font-size:13px}
.assessment-review{background:#fff;border:1px solid #e2e5ef;border-radius:10px;margin-bottom:12px;overflow:hidden}
.assessment-review--active{border-color:#b9aff1}.assessment-review-heading{padding:20px 24px;border-bottom:1px solid #eef0f5}.assessment-review h3{font-size:17px;margin:0}
.assessment-group{padding:22px 24px 0}.assessment-group h4{font-size:15px;color:#6554cf;padding-bottom:12px;border-bottom:1px solid #e7e8f0;margin-bottom:20px}
.assessment-field{margin-bottom:24px}.vendor-assessment .assessment-field label{display:block!important;position:static!important;transform:none!important;font-weight:600;margin:0 0 6px!important}
.assessment-field-meta{font-size:12px;color:#697386;margin-bottom:8px}.assessment-instructions{white-space:pre-line;font-size:14px;color:#697386;line-height:1.6;margin-bottom:12px}
.vendor-assessment .assessment-field .form-control{box-sizing:border-box!important;width:100%;background:#fff;border:1px solid #ccd1df;border-radius:6px;padding:12px 14px!important;height:auto!important;min-height:46px;margin:0;font-size:15px}
.vendor-assessment .assessment-field textarea.form-control{min-height:110px;resize:vertical}.vendor-assessment .assessment-field .form-control:focus{border-color:#6c5dd3;box-shadow:0 0 0 3px #6c5dd31a;outline:none}
.vendor-assessment .assessment-field .assessment-number{max-width:320px}.assessment-actions{display:flex;justify-content:flex-end;gap:12px;flex-wrap:wrap;padding:20px 24px;border-top:1px solid #e7e8f0}.assessment-actions .btn{margin:0}
.assessment-waiting{padding:20px 24px;color:#697386;margin:0}.assessment-results{padding:0 24px;margin:0}.assessment-results>div{padding:16px 0;border-bottom:1px solid #eef0f5}.assessment-results>div:last-child{border:0}.assessment-results dt{font-weight:600;margin-bottom:6px}.assessment-results dd{white-space:pre-line;margin:0;color:#596477;overflow-wrap:anywhere}
@media(max-width:575px){.assessment-overview{grid-template-columns:1fr;gap:14px}.assessment-review-heading,.assessment-group,.assessment-actions{padding:16px}.assessment-actions .btn{flex:1}.vendor-assessment .assessment-heading h1{font-size:22px!important}}
.vendor-assessment .assessment-rating{border:0;padding:0;margin:0;min-width:0}
.assessment-stars{display:flex;align-items:center;gap:8px;position:relative;width:max-content;max-width:100%}
.vendor-assessment .assessment-field .assessment-star{display:flex!important;align-items:center;justify-content:center;position:relative!important;width:44px;height:44px;margin:0!important;cursor:pointer;font-size:36px;line-height:1;color:#a4abba;border-radius:6px;transition:color .12s}
.vendor-assessment .assessment-field .assessment-star.is-filled{color:#b77900}
.assessment-star-input{position:absolute!important;width:1px!important;height:1px!important;padding:0!important;opacity:0;overflow:hidden}
.assessment-star-input:focus-visible + .assessment-star{outline:2px solid #6c5dd3;outline-offset:2px}
.assessment-rating-description{margin:8px 0 0;color:#596477;font-size:14px;min-height:24px}
</style>

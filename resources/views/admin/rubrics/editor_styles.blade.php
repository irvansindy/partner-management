<style>
.rubric-editor {max-width:1160px;margin:auto}
.rubric-heading,.rubric-actions,.rubric-tabs {display:flex;align-items:center;gap:.65rem;flex-wrap:wrap}
.rubric-heading {justify-content:space-between;margin:.65rem 0 1.25rem}
.rubric-heading h1 {display:inline;margin-right:.65rem;font-size:1.65rem}
.rubric-card {padding:clamp(1rem,2.5vw,1.75rem);margin-bottom:1rem;border-radius:.7rem}
.rubric-card h2,.rubric-card summary {font-size:1.15rem;font-weight:600}
.rubric-card h2 {margin:0 0 1rem}
.rubric-card summary {cursor:pointer}
.rubric-editor label {min-width:0;margin-bottom:0}
.rubric-editor fieldset {min-inline-size:0}
.rubric-editor .form-control {display:block;box-sizing:border-box!important;min-width:0;max-width:100%;width:100%;margin:.35rem 0 0}
.rubric-editor input.form-control,.rubric-editor select.form-control {
    height:2.875rem;min-height:2.875rem;padding:.625rem .875rem;
    font-size:1rem;line-height:1.5;
}
.rubric-editor select.form-control {appearance:auto}
.rubric-editor textarea.form-control {resize:vertical}
.rubric-editor .rubric-metadata {display:grid;grid-template-columns:minmax(0,2fr) repeat(2,minmax(0,1fr));gap:1rem;margin:0}
.rubric-editor .rubric-metadata > label {width:100%;max-width:none;padding:0;margin:0}
.rubric-editor .rubric-fields {display:grid;grid-template-columns:minmax(0,1.25fr) repeat(2,minmax(0,1fr)) repeat(2,minmax(0,.8fr));gap:1rem;align-items:start}
.rubric-editor .rubric-fields > [hidden] {display:none!important}
.rubric-editor [data-scoring] {grid-template-columns:repeat(3,minmax(0,1fr));margin-top:1rem}
.rubric-editor [data-scoring][hidden] {display:none!important}
.rubric-instructions {margin-top:1rem}
.rubric-instructions > label {display:block;width:100%}
.rubric-tabs {gap:0;border-bottom:1px solid #dfe1eb}
.rubric-tabs button {background:transparent;border:0;border-bottom:3px solid transparent;padding:.65rem 1rem;color:#48516a}
.rubric-tabs button.active {border-color:#6550db;color:#513bb9;font-weight:600}
.rubric-empty {padding:1rem;background:#f6f7fa;color:#515971;border-radius:.4rem}
.rubric-editor [data-list]:has([data-row]) + .rubric-empty {display:none}
.rubric-grid {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,155px),1fr));gap:.9rem;align-items:end}
.rubric-wide {grid-column:1/-1}
.rubric-preview,.rubric-editor [data-row] .rubric-actions {margin-top:1rem}
.rubric-editor footer {justify-content:flex-end;border-top:1px solid #dfe1eb;padding-top:1rem}
.rubric-editor #panel-qualitative .rubric-fields {grid-template-columns:minmax(0,1.25fr) repeat(2,minmax(0,1fr))}
@media(max-width:991px){
  .rubric-editor .rubric-fields,.rubric-editor #panel-qualitative .rubric-fields {grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media(max-width:575px){
  .rubric-editor .rubric-fields,.rubric-editor #panel-qualitative .rubric-fields {grid-template-columns:minmax(0,1fr)}
}
@media(max-width:767px){.rubric-editor .rubric-metadata {grid-template-columns:1fr}.rubric-heading {align-items:flex-start}.rubric-editor footer .btn {flex:1}}
</style>

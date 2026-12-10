<script>
(() => {
 const container = document.getElementById('rubric-stage-sections');
 const form = container.closest('form');
 const flowSelect = form.elements.approval_flow_id;
 const flows = @json($approvalFlows);
 const names = @json($reviewerNames);
 const snapshot = @json($rubric->approval_stages);
 const readonly = @json($rubric->status !== 'draft');
 let rows = @json(array_values(old('criteria', $rubric->criteria)));
 let previousFlow = flowSelect.value;
 const groups = ['quantitative', 'qualitative'];
 const labels = { quantitative: @json(__('rubric.quantitative')), qualitative: @json(__('rubric.qualitative')) };
 const addLabels = { quantitative: @json(__('rubric.add_quantitative')), qualitative: @json(__('rubric.add_qualitative')) };
 function renumber() {
   container.querySelectorAll('[data-row]').forEach((row,i) => row.querySelectorAll('[name]').forEach(input => input.name = input.name.replace(/^criteria\[[^\]]+\]/, 'criteria['+i+']')));
 }
 function typeFields(row) {
   const type = row.querySelector('[data-type]').value;
   const scoring = row.querySelector('[data-scoring]');
   scoring.hidden = type === 'narrative';
   scoring.querySelectorAll('input,select').forEach(input => input.disabled = scoring.hidden);
   const unit = row.querySelector('[data-unit]');
   if (unit) {
     const ratio = type === 'ratio';
     if (ratio && !unit.readOnly) unit.dataset.customUnit = unit.value === '%' ? '' : unit.value;
     if (ratio) unit.value = '%';
     else if (unit.readOnly) unit.value = unit.dataset.customUnit || '';
     unit.readOnly = ratio;
     const examples = {
       ratio: @json(__('rubric.unit_ratio_example')),
       target: @json(__('rubric.unit_target_example')),
       checklist: @json(__('rubric.unit_checklist_example')),
       frequency: @json(__('rubric.unit_frequency_example'))
     };
     unit.placeholder = examples[type] || '';
     row.querySelector('[data-unit-help]').textContent = ratio ? @json(__('rubric.unit_ratio_help')) : examples[type] + '. ' + @json(__('rubric.unit_help'));
   }
   const target = row.querySelector('[data-target]');
   if (target) { target.hidden = type !== 'target'; target.querySelector('input').disabled = target.hidden; target.querySelector('input').required = !target.hidden; }
   const rating = type === 'rating';
   const details = row.querySelector('textarea');
   row.querySelector('[data-details-label]').hidden = rating;
   details.required = !rating;
   row.querySelector('[data-rating-fields]').hidden = !rating;
   const anchors = details.value.split(/\r\n|[\n\r\u0085\u2028\u2029]/).map(value => value.trim()).filter(value => value !== '');
   row.querySelectorAll('[data-rating-score]').forEach((input,index) => {
     input.disabled = !rating;
     input.required = rating;
     if (!input.dataset.initialized) { input.value = anchors[index] || ''; input.dataset.initialized = '1'; }
     input.oninput = () => { details.value = Array.from(row.querySelectorAll('[data-rating-score]')).map(field => field.value.trim()).join('\n'); };
   });
   row.querySelector('[data-rating-help]').hidden = type !== 'rating';
 }
 function addRow(list, group, key, value = {}) {
   list.append(document.getElementById('rubric-row-'+group).content.cloneNode(true));
   const row = list.lastElementChild;
   row.querySelectorAll('[name]').forEach(input => {
     const field = input.name.match(/\[([^\]]+)\]$/)[1];
     if (field === 'stage') input.value = key;
     else if (value[field] !== undefined) input.value = value[field];
   });
   typeFields(row); renumber();
 }
 function render() {
   container.replaceChildren();
   const flow = flows.find(item => String(item.id) === flowSelect.value);
   const stages = readonly && snapshot ? snapshot : (flow ? flow.stages : []);
   document.getElementById('rubric-stage-empty').hidden = stages.length > 0;
   stages.forEach((stage,index) => {
     const key = 'step_'+(index+1);
     const section = document.createElement('section');
     section.className = 'border rounded p-3 mb-4';
     const heading = document.createElement('h3');
     heading.style.fontSize = '18px';
     heading.textContent = @json(__('rubric.stage_number')).replace(':number', index+1);
     const people = document.createElement('p'); people.className = 'text-muted';
     people.textContent = stage.users.map(id => names[id] || '#'+id).join(', ');
     section.append(heading, people);
     const tabs = document.createElement('div'); tabs.className = 'rubric-tabs mb-3'; tabs.setAttribute('role','tablist');
     section.append(tabs); container.append(section);
     groups.forEach((group,groupIndex) => {
       const tab = document.createElement('button'); tab.type = 'button'; tab.className = 'nav-link'; tab.textContent = labels[group];
       tab.id = key+'-tab-'+group; tab.setAttribute('role','tab'); tab.setAttribute('aria-controls',key+'-'+group);
       tabs.append(tab);
       const panel = document.createElement('div'); panel.id = key+'-'+group; panel.setAttribute('role','tabpanel'); panel.setAttribute('aria-labelledby',tab.id);
       const list = document.createElement('div'); panel.append(list); section.append(panel);
       rows.filter(row => (row.stage === key || row.stage === stage.criteria_stage) && (['narrative','rating'].includes(row.type) ? 'qualitative' : 'quantitative') === group)
         .forEach(row => addRow(list,group,key,row));
       if (!readonly) {
         const add = document.createElement('button'); add.type = 'button'; add.className = 'btn btn-outline-primary mb-3'; add.textContent = addLabels[group];
         add.onclick = () => { addRow(list,group,key); list.lastElementChild.querySelector('input:not([type="hidden"])').focus(); };
         panel.append(add);
       }
       function activate() {
         Array.from(tabs.children).forEach(button => {
           const active = button === tab; button.classList.toggle('active', active); button.setAttribute('aria-selected',String(active)); button.tabIndex = active ? 0 : -1;
           document.getElementById(button.getAttribute('aria-controls')).hidden = !active;
         });
       }
       tab.onclick = activate;
       tab.onkeydown = event => { if (['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) { event.preventDefault(); const next = tabs.children[event.key === 'Home' ? 0 : event.key === 'End' ? 1 : 1-groupIndex]; next.click(); next.focus(); } };
       panel.hidden = groupIndex !== 0; tab.setAttribute('aria-selected',String(groupIndex === 0)); tab.tabIndex = groupIndex === 0 ? 0 : -1; tab.classList.toggle('active',groupIndex === 0);
       list.onchange = event => { if (event.target.matches('[data-type]')) typeFields(event.target.closest('[data-row]')); };
       list.onclick = event => {
         const row = event.target.closest('[data-row]');
         if (!row) return;
         switch(event.target.dataset.op) {
           case 'remove': row.remove(); break;
           case 'up': if(row.previousElementSibling) list.insertBefore(row,row.previousElementSibling); break;
           case 'down': if(row.nextElementSibling) list.insertBefore(row.nextElementSibling,row); break;
           default: return;
         }
         renumber();
       };
     });
   });
 }
 flowSelect.addEventListener('change', () => {
   if (container.querySelector('[data-row]') && !window.confirm(@json(__('rubric.change_flow_warning')))) { flowSelect.value = previousFlow; return; }
   if (previousFlow) rows = [];
   previousFlow = flowSelect.value; render();
 });
 form.addEventListener('invalid', event => {
   const panel = event.target.closest('[role="tabpanel"]');
   if(panel) document.getElementById(panel.getAttribute('aria-labelledby')).click();
 }, true);
 render();
})();
</script>

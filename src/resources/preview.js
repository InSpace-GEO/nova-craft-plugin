(() => {
function setupConnection(shell) {
  const panel = shell.querySelector('[data-nova-connection]');
  const layout = shell.querySelector('[data-layout-panel]');
  const form = panel.querySelector('form');
  const status = panel.querySelector('[role=status]');
  const history = panel.querySelector('tbody');
  const refresh = panel.querySelector('[data-refresh]');
  const refreshLog = panel.querySelector('[data-refresh-log]');
  const buttons = [...shell.querySelectorAll('[data-panel]')];
  const checkDeliveries = panel.querySelector('[data-check-deliveries]');
  let deliveryOwner = null;
  let loaded = false;
  let busy = false;

  async function request(operation,deliveryId,owner) {
    if (busy) return;
    busy = true;
    const refreshingLog = operation === 'read' && loaded;
    const data = new FormData(form);
    data.set('operation', operation);
    if (operation === 'retryDelivery') {
      data.set('delivery_id',deliveryId);
    }
    if (operation === 'retryDelivery' || operation === 'checkDeliveries') data.set('layoutOwner',owner);
    if (operation !== 'save') {
      for (const name of ['base_url', 'site_id', 'token', 'webhook_secret', 'posting_username','publication_mode']) data.delete(name);
    }
    form.querySelector('fieldset').disabled = true;
    refresh.disabled = true;
    refreshLog.disabled = true;
    if (checkDeliveries) checkDeliveries.disabled = true;
    status.textContent = 'Loading…';
    try {
      const response = await fetch(form.getAttribute('action'), {method:'POST', body:data, headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
      if (response.status === 403) throw Error('Administrator access is required to manage the NOVA connection.');
      const result = await response.json();
      if (!response.ok || !Array.isArray(result.events)) throw Error(result.error || 'Could not load the connection.');
      if (!loaded || operation === 'save') {
        form.elements.base_url.value = result.base_url;
        form.elements.site_id.value = result.site_id;
        form.elements.posting_username.value = result.posting_username || '';
        form.elements.publication_mode.value = result.publication_mode || 'draft';
        for (const [name, configured] of [['token',result.has_token], ['webhook_secret',result.has_secret]]) {
          form.elements[name].value = '';
          form.elements[name].placeholder = configured ? 'Configured · leave blank to keep' : 'Enter credential';
        }
      }
      shell.dispatchEvent(new CustomEvent('nova-layout-owner',{detail:result.layoutOwner}));
      loaded = true;
      deliveryOwner = result.can_retry_deliveries && !result.discovery_auth_status ? result.layoutOwner : null;
      refresh.disabled = !result.has_token;
      refresh.textContent = result.more_history ? 'Load more deliveries' : 'Refresh deliveries';
      history.replaceChildren();
      for (const event of result.events.sort((a,b) => b.created_at.localeCompare(a.created_at))) {
        const row = history.insertRow();
        for (const value of [event.created_at,event.id,event.version]) row.insertCell().textContent = value;
      }
      const log = panel.querySelector('[data-delivery-log]');
      const failed = panel.querySelector('[data-failed-deliveries]');
      const discovery = panel.querySelector('[data-discovery-retry]');
      const completed = panel.querySelector('[data-discovery-completed]');
      completed.hidden = !result.has_token;
      completed.textContent = result.discovery_completed_at
        ? 'Last completed delivery check: ' + new Date(result.discovery_completed_at * 1000).toLocaleString()
        : 'No completed delivery check recorded for this connection.';
      const delay = result.discovery_retry;
      discovery.hidden = !delay;
      if (delay) {
        const date = new Date(delay.due*1000);
        const reason = delay.http_status ? ' (HTTP '+delay.http_status+')' : '';
        const deadline = !Number.isFinite(date.getTime()) ? 'Waiting for posting-service.' :
          date.getTime() <= Date.now() ? 'The pending notification is ready to retry.' : 'Earliest retry: '+date.toLocaleString()+'.';
        discovery.textContent = result.discovery_delay_unbounded
          ? 'Delivery discovery stopped'+reason+'. The retry delay exceeds the supported range. Check with posting-service and save a replacement token to resume.'
          : 'Delivery discovery failed'+reason+'. '+deadline;
      }
      const failedRows = failed.querySelector('tbody');
      failedRows.replaceChildren();
      for (const job of result.failed_deliveries || []) {
        const row = failedRows.insertRow();
        row.insertCell().textContent = job.id;
        row.insertCell().textContent = job.error;
        const date = new Date(job.due*1000);
        row.insertCell().textContent = job.block_reason === 'waiting_for_original' ? 'Resumes when the original is delivered'
          : job.block_reason === 'authentication_required' ? 'Check the site token and save the connection before resuming'
          : job.block_reason === 'site_ineligible' ? 'Check site access with posting-service and save the connection before resuming'
          : job.block_reason === 'remote_identity_conflict' ? 'Review delivery conflict before resuming'
          : job.block_reason === 'retry_after_out_of_bounds' ? 'Service requested a delay longer than 24 hours. Review before resuming.'
          : job.blocked ? 'Stopped after '+job.failures+' failed attempts' : !job.due ? 'Queued' : Number.isFinite(date.getTime()) ? date.toLocaleString() : 'Waiting for posting-service';
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.textContent = job.blocked ? 'Resume delivery' : 'Retry delivery';
        retry.disabled = !job.retry_allowed || Boolean(result.discovery_auth_status) || !result.can_retry_deliveries;
        retry.addEventListener('click',() => request('retryDelivery',job.id,result.layoutOwner));
        row.insertCell().append(retry);
      }
      failed.hidden = !failedRows.rows.length;
      log.replaceChildren();
      for (const entry of result.log || []) {
        const row = log.insertRow();
        for (const value of [entry.at, entry.id, entry.message]) row.insertCell().textContent = value;
      }
      panel.querySelector('[data-log-empty]').hidden = !!result.log?.length;
      panel.querySelector('[data-empty]').hidden = !!result.events.length;
      status.textContent = operation === 'save' ? 'Connection saved.' : operation === 'refresh' ? 'Delivery history refreshed.' : '';
      if (result.discovery_auth_status) {
        status.textContent = 'Delivery discovery paused (HTTP ' + result.discovery_auth_status + '). Check the website token and its delivery-read access, then save the connection to retry.';
      } else if (operation === 'retryDelivery') {
        status.textContent = 'Retry queued. Refresh the delivery log to see the result.';
      } else if (operation === 'checkDeliveries') {
        status.textContent = 'Delivery check queued. Refresh the delivery log to see the result.';
      } else if (result.resume_discovery) {
        status.textContent = 'Connection saved. Retrying delivery discovery.';
      } else if (refreshingLog) {
        status.textContent = 'Delivery log refreshed.';
      }
    } catch (error) {
      status.textContent = error.message;
      refresh.disabled = !loaded;
    } finally {
      form.querySelector('fieldset').disabled = !loaded;
      refreshLog.disabled = false;
      if (checkDeliveries) checkDeliveries.disabled = !deliveryOwner;
      busy = false;
    }
  }
  buttons.forEach(button => button.addEventListener('click', () => {
    const show = button.dataset.panel === 'connection';
    panel.hidden = !show;
    layout.hidden = show;
    buttons.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
    if (show && !loaded) request('read');
  }));
  form.addEventListener('submit', event => {event.preventDefault(); request('save');});
  refresh.addEventListener('click', () => request('refresh'));
  checkDeliveries?.addEventListener('click', () => request('checkDeliveries',null,deliveryOwner));
  refreshLog.addEventListener('click', () => request('read'));
}

function setupWizard(shell) {
  setupConnection(shell);
  const destination = shell.querySelector('[data-destination]');
  const nav = shell.querySelector('.nova-steps');
  const steps = [...nav.querySelectorAll('button')];
  const editors = [...shell.querySelectorAll('.nova-editor')];
  const choices = destination.querySelector('.nova-choices');
  choices.replaceChildren();
  let active = editors.find(editor => editor.querySelector('form'));
  const site = destination.querySelector('[data-mapping-site]');
  if (site) site.addEventListener('change', () => {
    const url = site.value;
    // Keep the displayed site correct if the user cancels the unsaved-changes prompt.
    site.selectedIndex = [...site.options].findIndex(option => option.defaultSelected);
    window.location.assign(url);
  });
  let furthest = 1;
  function render(step) {
    shell.dataset.step = step;
    nav.hidden = false;
    destination.hidden = step !== 1;
    furthest = Math.max(furthest, step);
    steps.forEach((button, i) => {
      button.disabled = i + 1 > furthest;
      if (i + 1 === step) button.setAttribute('aria-current','step');
      else button.removeAttribute('aria-current');
    });
    editors.forEach(editor => { editor.hidden = editor !== active || step === 1; });
    if (step > 1) {
      active.querySelector('form').dispatchEvent(new Event('nova-preview-open'));
      if (step === 3) active.querySelector('form').dispatchEvent(new Event('nova-rules-open'));
      active.querySelector('.nova-head h2').textContent = step === 2 ? 'Choose a design' : 'Content rules';
    }
  }
  for (const editor of editors) {
    const form = editor.querySelector('form');
    const name = editor.dataset.destinationName || editor.querySelector('h2').textContent.trim();
    editor.dataset.destinationName = name;
    const choice = document.createElement('button');
    choice.type = 'button';
    choice.className = 'nova-choice';
    const title = document.createElement('strong');
    title.textContent = name;
    const description = document.createElement('span');
    description.textContent = form ? 'Static template · Choose an example →' : editor.querySelector('.nova-controls')?.textContent;
    choice.append(title, description);
    choice.disabled = !form;
    choice.addEventListener('click', () => {
      if (active !== editor) furthest = 1;
      active = editor;
      render(2);
      editor.querySelector('select')?.focus();
    });
    choices.append(choice);
    if (!form) continue;
    const controls = form.querySelector('.nova-controls');
    if (!controls.querySelector('[data-next]')) {
      const next = document.createElement('button');
      next.type = 'button';
      next.className = 'nova-save';
      next.dataset.next = '';
      next.textContent = 'Continue to content rules';
      controls.append(next);
    }
    const next = controls.querySelector('[data-next]');
    next.onclick = () => { render(3); form.elements.field.focus(); };
    next.disabled = !form.querySelector('select')?.options.length;
  }
  steps.forEach(button => button.onclick = () => render(Number(button.dataset.step)));
  render(1);
}

function setupRules(form) {
  let renewSession = false;
  async function requestLayout(data) {
    const expired = 'Your admin session needs to be renewed. Sign in again in another tab, then retry here. Your edits are still in this tab.';
    if (renewSession) {
      const page = await fetch(location.href,{cache:'no-store',mode:'same-origin'});
      const documentCopy = new DOMParser().parseFromString(await page.text(),'text/html');
      const fresh = documentCopy.querySelector('form.nova-workspace');
      const name = form.dataset.csrfName;
      const token = fresh?.elements.namedItem(name)?.value;
      if (!token) throw Error(expired);
      form.elements.namedItem(name).value = token;
      data.set(name,token);
      renewSession = false;
    }
    const response = await fetch(form.dataset.ruleUrl,{method:'POST',body:data,mode:'same-origin',
      headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
    const result = await response.json().catch(() => null);
    const staleToken = response.status === 400 && typeof result?.message === 'string' &&
      (result.message === 'Unable to verify your data submission.' || result.message === form.dataset.csrfError);
    if (response.status === 401 || response.status === 419 || staleToken) {
      renewSession = true;
      throw Error(expired);
    }
    return {response,result};
  }
  const shell = form.closest('[data-nova-wizard]');
  const entry = form.querySelector('select');
  const field = form.elements.field;
  const type = shell.querySelector('[data-type]');
  const purpose = form.elements.purpose;
  const instructions = form.elements.instructions;
  const templateInstructions = form.elements.templateInstructions;
  const required = form.querySelector('[data-require-value]');
  const label = form.elements.customPurpose;
  const save = form.querySelector('[data-save-layout]');
  const sectionSync = form.querySelector('[data-sync-section]');
  const reload = form.querySelector('[data-reload-rule]');
  const status = form.querySelector('[data-rule-status]');
  const seo = form.querySelector('[data-seo-fields]');
  const edits = new Map();
  let owner = '';
  const scope = () => JSON.stringify([owner,type.value,entry.value]);
  let model;
  let active;
  let ticket = 0;


  function movingFrom(target) {
    return Object.keys(model.repairs).find(handle => model.repairs[handle] === target && target !== '');
  }
  function rule(handle, source = movingFrom(handle)) {
    return model.changes[handle] ?? (source ? model.fields[source] : model.fields[handle]) ?? {purpose:'unmapped', instructions:''};
  }
  const overview = form.querySelector('[data-field-overview]');
  const search = overview.querySelector('[data-field-search]');
  const filter = overview.querySelector('[data-field-filter]');
  const results = overview.querySelector('[data-field-results]');
  let lastPreviewStates = '';
  function missingFields() {
    return Object.keys(model?.fields || {}).filter(handle => !Object.hasOwn(model.purposes,handle));
  }
  function focusRepair(handle) {
    const group = form.querySelector('[data-missing-fields]');
    group.open = true;
    [...group.querySelectorAll('[data-repair-handle]')].find(select => select.dataset.repairHandle === handle)?.focus();
  }
  function renderOverview() {
    const states = Object.create(null);
    const query = search.value.trim().toLocaleLowerCase();
    const rows = document.createDocumentFragment();
    function addRow(handle,label,description,state) {
      if (filter.value && state !== filter.value) return;
      if (query && !(label+' '+handle+' '+description).toLocaleLowerCase().includes(query)) return;
      const button = document.createElement('button');
      button.type = 'button';
      button.dataset.handle = handle;
      if (state === 'missing') button.dataset.missing = '';
      else button.setAttribute('aria-pressed',String(handle === field.value));
      const name = document.createElement('strong');
      name.textContent = label;
      const info = document.createElement('span');
      info.textContent = description;
      button.append(name,info);
      rows.append(button);
    }
    const moving = new Map(Object.entries(model?.repairs || {}).filter(([,target]) => target).map(([missing,target]) => [target,missing]));
    for (const option of model ? field.options : []) {
      const handle = option.value;
      if (!Object.hasOwn(model.purposes,handle)) continue;
      const source = moving.get(handle);
      const current = rule(handle, source ?? null);
      const state = ['unmapped','omit'].includes(current.purpose) ? current.purpose : 'mapped';
      states[handle] = state;
      if (!overview.open) continue;
      const label = option.textContent.trim();
      const description = state === 'mapped'
        ? 'Mapped · ' + (current.label || model.purposes[handle]?.[current.purpose] || current.purpose)
        : state === 'omit' ? 'Omitted from new pages' : 'Keep existing content';
      addRow(handle,label,source ? description + ' · Moving from ' + source : description,state);
    }
    const serialized = JSON.stringify(states);
    if (serialized !== lastPreviewStates) {
      lastPreviewStates = serialized;
      form.dispatchEvent(new CustomEvent('nova-preview-states',{detail:states}));
    }
    if (!overview.open) return;
    for (const handle of missingFields()) {
      const target = model.repairs[handle];
      const saved = model.fields[handle];
      const action = target === '' ? 'Removal pending' : target ? 'Moving to ' + target : 'Review saved rule';
      addRow(handle,handle,'Missing field · ' + (saved.label || saved.purpose) + ' · ' + action,'missing');
    }
    results.replaceChildren(rows);
    overview.querySelector('[data-field-empty]').hidden = results.childElementCount > 0;
  }
  search.addEventListener('input',renderOverview);
  filter.addEventListener('change',renderOverview);
  overview.addEventListener('toggle',renderOverview);
  results.addEventListener('click',event => {
    const button = event.target.closest('button[data-handle]');
    if (!button) return;
    if (button.hasAttribute('data-missing')) { focusRepair(button.dataset.handle); return; }
    field.value = button.dataset.handle;
    field.dispatchEvent(new Event('change'));
    purpose.focus();
  });
  function warnBeforeLeaving(event) {
    event.preventDefault();
    event.returnValue = '';
  }
  function updateLeaveWarning() {
    if ([...edits.values()].some(layout => layout.edited)) {
      window.addEventListener('beforeunload', warnBeforeLeaving);
    } else {
      window.removeEventListener('beforeunload', warnBeforeLeaving);
    }
  }
  function savedLayoutStatus() {
    if (model.differentExample) return 'These rules belong to this destination. Save to use the selected example for future deliveries.';
    if (!model.revision) return 'New layout.';
    const count = missingFields().length;
    const revision = 'Saved layout · Revision ' + model.revision;
    return count ? revision + ' · ' + count + (count === 1 ? ' missing field' : ' missing fields') : revision;
  }
  function updateEditStatus() {
    model.edited = model.templateInstructions !== model.savedInstructions || Object.keys(model.changes).length > 0 || Object.keys(model.repairs).length > 0;
    updateLeaveWarning();
    status.textContent = model.edited ? 'Unsaved layout changes.' : savedLayoutStatus();
  }
  function matchesSavedRule(handle, value) {
    const saved = model.fields[handle];
    if (!saved) return value.purpose === 'unmapped';
    if (value.purpose !== saved.purpose) return false;
    if (value.purpose === 'omit') return true;
    return (value.instructions || '') === (saved.instructions || '')
      && (model.requiredFields.includes(handle) || Boolean(value.required) === Boolean(saved.required))
      && (value.purpose !== 'custom' || value.label === saved.label);
  }
  function dirty(handle, value) {
    const source = movingFrom(handle);
    const wasChanged = Object.hasOwn(model.changes, handle);
    // Submit an edited move as one atomic removal and replacement.
    if (source) model.repairs[source] = '';
    if (model.revision && matchesSavedRule(handle, value)) delete model.changes[handle];
    else model.changes[handle] = value;
    if (source || wasChanged !== Object.hasOwn(model.changes, handle)) renderRepairs();
    updateEditStatus();
  }
  function showMatrixFields(labels) {
    const previous = field.value;
    field.querySelectorAll('[data-matrix-field]').forEach(option => option.remove());
    for (const [handle,label] of Object.entries(labels || {})) {
      const option = new Option(label,handle);
      option.dataset.matrixField = '';
      option.dataset.valueType = model.matrixTypes?.[handle] || 'text';
      field.add(option);
    }
    if ([...field.options].some(option => option.value === previous)) field.value = previous;
  }
  function renderField() {
    sectionSync.hidden = !model?.sectionPrefix;
    if (model?.sectionPrefix) sectionSync.textContent = 'Sync for ' + model.sectionPrefix;
    if (!model) return;
    const handle = field.value;
    const current = rule(handle);
    const options = {...model.purposes[handle]};
    if (!(current.purpose in options)) options[current.purpose] = 'Existing mapping: ' + current.purpose;
    purpose.replaceChildren(...Object.entries(options).map(([value, text]) => new Option(text, value)));
    purpose.value = current.purpose;
    const imageDestination = model.imageDestinations?.[handle];
    const imageNote = form.querySelector('[data-image-destination]');
    if (imageNote) {
      imageNote.hidden = !imageDestination || current.purpose !== 'image_url';
      imageNote.textContent = imageNote.hidden ? '' : `Use the original URL of an image the posting user can select in “${imageDestination.volume}” on “${imageDestination.site}”. Import new images into that volume before delivery.`;
    }
    const mapped = !['unmapped','omit'].includes(current.purpose);
    required.closest('label').hidden = !mapped;
    required.disabled = model.requiredFields.includes(handle);
    required.checked = mapped && (required.disabled || current.required === true);
    instructions.value = current.instructions || '';
    label.value = current.label || '';
    label.closest('label').hidden = current.purpose !== 'custom';
    form.querySelector('[data-guidance]').hidden = ['unmapped', 'omit'].includes(current.purpose);
    if (current.purpose === 'custom') form.querySelector('[data-guidance]').open = true;
    renderOverview();
  }
  function renderRepairs() {
    const group = form.querySelector('[data-missing-fields]');
    const list = group.querySelector('[data-repair-list]');
    const focused = document.activeElement?.dataset.repairHandle;
    list.replaceChildren();
    const missing = missingFields();
    group.hidden = missing.length === 0;
    const reserved = new Set(Object.values(model.repairs));
    for (const handle of missing) {
      const saved = model.fields[handle];
      const row = document.createElement('label');
      row.textContent = handle + ' · ' + (saved.label || saved.purpose);
      const select = document.createElement('select');
      select.dataset.repairHandle = handle;
      select.add(new Option('Keep rule for now', 'keep'));
      select.add(new Option('Remove rule from layout', 'remove'));
      for (const option of field.options) {
        const target = option.value;
        if ((reserved.has(target) && model.repairs[handle] !== target)
            || Object.hasOwn(model.fields, target) || Object.hasOwn(model.changes, target)
            || !Object.hasOwn(model.purposes[target] || {}, saved.purpose)) continue;
        select.add(new Option('Move to ' + option.textContent.trim(), 'move:' + target));
      }
      const selected = model.repairs[handle];
      select.value = selected === undefined ? 'keep' : selected === '' ? 'remove' : 'move:' + selected;
      select.onchange = () => {
        if (select.value === 'keep') delete model.repairs[handle];
        else model.repairs[handle] = select.value === 'remove' ? '' : select.value.slice(5);
        renderField();
        renderSeo();
        renderRepairs();
        updateEditStatus();
      };
      row.append(select);
      list.append(row);
      if (focused === handle) select.focus({preventScroll:true});
    }
  }
  function customSeoField(handle) {
    const allowed = model.purposes[handle];
    return handle !== 'title' && handle !== 'slug' && allowed && Object.hasOwn(allowed,'title') && Object.hasOwn(allowed,'meta_description');
  }
  function renderSeo(focusHandle) {
    seo.replaceChildren();
    for (const source of model.sectionSeoSources || []) {
      const note = document.createElement('p');
      note.textContent = `For the inherited ${source.property}, SEOmatic uses ${source.fields.join(', then ')}.`;
      seo.append(note);
    }
    for (const source of model.customSeoSources || []) {
      const note = document.createElement('p');
      note.textContent = `This example uses a custom ${source.property} in “${source.field}”. Craft copies that override to new drafts. To use the mapped value, choose an example that inherits its ${source.property}.`;
      seo.append(note);
    }
    const available = [];
    for (const dest of field.options) {
      const handle = dest.value;
      if (!Object.hasOwn(model.purposes,handle)) continue;
      const customField = customSeoField(handle);
      const detected = model.seoSources[handle];
      const current = rule(handle).purpose;
      const source = customField && ['title','meta_description'].includes(current) ? current : detected;
      if (!source) {
        if (customField && current === 'unmapped') available.push(dest);
        continue;
      }
      const row = document.createElement('div');
      const title = document.createElement('label');
      const enabled = document.createElement('input');
      enabled.type = 'checkbox';
      enabled.checked = rule(handle).purpose === source;
      title.append(enabled, document.createTextNode(' ' + dest.textContent.trim() + ' ← NOVA ' + (source === 'title' ? 'title' : 'meta_description')));
      const guidance = document.createElement('label');
      guidance.textContent = 'Optional instructions';
      const text = document.createElement('textarea');
      text.maxLength = 1000;
      text.value = rule(handle).instructions || '';
      guidance.append(text);
      guidance.hidden = !enabled.checked;
      const update = () => {
        guidance.hidden = !enabled.checked;
        dirty(handle, {purpose:enabled.checked ? source : 'unmapped', instructions:text.value, required:rule(handle).required === true});
        if (field.value === handle) renderField();
        else renderOverview();
      };
      enabled.onchange = () => {
        update();
        if (!enabled.checked && source !== detected) renderSeo(handle);
      };
      text.oninput = update;
      row.append(title, guidance);
      seo.append(row);
      if (focusHandle === handle) enabled.focus();
    }
    for (const handle of missingFields()) {
      const source = model.fields[handle].purpose;
      if (!['title','meta_description'].includes(source)) continue;
      const review = document.createElement('button');
      review.type = 'button';
      review.className = 'nova-button-text';
      review.textContent = 'Review missing field · ' + handle + ' ← NOVA ' + source;
      review.onclick = () => focusRepair(handle);
      seo.append(review);
    }
    if (available.length) {
      const destination = document.createElement('select');
      destination.setAttribute('aria-label','Custom field for SEO');
      destination.add(new Option('Choose a custom field',''));
      for (const option of available) destination.add(new Option(option.textContent,option.value));
      const source = document.createElement('select');
      source.setAttribute('aria-label','NOVA metadata source');
      source.add(new Option('SEO title','title'));
      source.add(new Option('Meta description','meta_description'));
      const add = document.createElement('button');
      add.type = 'button';
      add.className = 'nova-button-text';
      add.textContent = 'Add SEO mapping';
      add.disabled = true;
      destination.onchange = () => { add.disabled = !destination.value; };
      add.onclick = () => {
        dirty(destination.value,{purpose:source.value,instructions:''});
        renderField();
        renderSeo(destination.value);
      };
      seo.append(destination,source,add);
      if (available.some(option=>option.value === focusHandle)) destination.focus();
    }
    if (!seo.children.length) seo.textContent = 'This design exposes no supported SEO title or meta description fields.';
  }
  function edit() {
    if (!model) return;
    const value = {purpose:purpose.value, instructions:instructions.value, required:required.checked};
    if (value.purpose === 'custom') value.label = label.value;
    dirty(field.value, value);
    renderField();
    if (model.seoSources[field.value] || customSeoField(field.value)) renderSeo();
  }
  async function load(operation = 'read') {
    if (!entry.value || shell.dataset.step !== '3') return;
    let identity = scope();
    if (operation === 'read' && edits.has(identity) && (edits.get(identity).busy || edits.get(identity).edited || Object.keys(edits.get(identity).changes).length || Object.keys(edits.get(identity).repairs).length)) {
      ticket++;
      active = identity;
      model = edits.get(identity);
      templateInstructions.value = model.templateInstructions;
      showMatrixFields(model.matrixLabels);
      form.dispatchEvent(new CustomEvent('nova-preview-values', {detail:model.previewValues}));
      renderField();
      renderSeo();
      renderRepairs();
      save.disabled = Boolean(model.conflict || model.busy);
      form.querySelector('[data-rule-inputs]').disabled = save.disabled;
      reload.hidden = !model.conflict;
      status.textContent = model.conflict ? 'A newer layout revision exists. Reload before saving.' :
        (model.edited || Object.keys(model.changes).length || Object.keys(model.repairs).length) ? 'Unsaved layout changes.' : savedLayoutStatus();
      return;
    }
    const seq = ++ticket;
    if (active !== identity) {
      model = null;
      renderOverview();
    }
    active = identity;
    const previous = edits.get(identity);
    const data = new FormData(form);
    data.set('operation', operation === 'reload' ? 'read' : operation);
    data.set('contentType', type.value);
    if (operation === 'saveLayout') {
      for (const change of Object.values(previous.changes)) {
        if (change.purpose === 'custom' && (!change.label?.trim() || !change.instructions?.trim())) {
          status.textContent = 'Enter a name and guidance for each custom purpose.';
          return;
        }
      }
      data.set('revision', String(previous.revision));
      data.set('layoutOwner',previous.layoutOwner);
      if (previous.differentExample) {
        if (!window.confirm('Use this example for the saved design? Existing field rules and earlier revisions will be kept.')) return;
        data.set('replaceExample','1');
      }
      data.set('changes', JSON.stringify(previous.changes));
      data.set('templateInstructions', previous.templateInstructions);
      data.set('repairs', JSON.stringify(previous.repairs));
    }
    if (form.dataset.ruleAction) data.set('action', form.dataset.ruleAction);
    const saving = operation === 'saveLayout';
    if (previous) previous.busy = true;
    save.disabled = true;
    form.querySelector('[data-rule-inputs]').disabled = true;
    reload.hidden = true;
    status.textContent = saving ? 'Saving layout…' : 'Loading layout…';
    try {
      const {response,result} = await requestLayout(data);
      if (saving && result?.conflict && (response.ok || response.status === 409)) {
        previous.conflict = true;
        if (active === identity) {
          status.textContent = result.ownerChanged ? 'The posting connection changed. Reload the layout before saving.' : 'Another editor saved a newer revision. Reload the layout before saving.';
          reload.hidden = false;
        }
        return;
      }
      if (!response.ok || !result) {
        const reason = response.status >= 400 && response.status < 500 && typeof result?.error === 'string'
          ? result.error : 'Could not load or save the layout. Retry or check your access.';
        throw new Error(reason);
      }
      if (!Number.isInteger(result.revision) || !result.purposes || !result.fields) throw new Error();
      const next = {templateInstructions:result.templateInstructions || '', savedInstructions:result.templateInstructions || '', differentExample:result.differentExample, revision:result.revision, purposes:result.purposes, seoSources:Object.assign(Object.create(null),result.seoSources), requiredFields:result.requiredFields || [], fields:result.fields, previewValues:result.previewValues, changes:Object.create(null), repairs:Object.create(null)};
      if (!result.revision) {
        for (const [handle,source] of Object.entries(result.initialSeoMappings ?? next.seoSources)) {
          if (Object.hasOwn(result.purposes[handle] || {},source)) next.changes[handle] = {purpose:source, instructions:''};
        }
      }
      if (seq !== ticket && operation === 'read') return;
      next.matrixLabels = result.matrixLabels;
      next.customSeoSources = result.customSeoSources;
      next.imageDestinations = result.imageDestinations;
      next.sectionSeoSources = result.sectionSeoSources;
      next.matrixTypes = result.matrixTypes;
      next.sectionPrefix = result.sectionPrefix;
      next.layoutOwner = result.layoutOwner;
      if (active === identity && owner !== result.layoutOwner) {
        if (operation === 'reload') edits.delete(identity);
        owner = result.layoutOwner;
        active = identity = scope();
      }
      edits.set(identity, next);
      updateLeaveWarning();
      if (active !== identity) return;
      model = next;
      templateInstructions.value = model.templateInstructions;
      showMatrixFields(model.matrixLabels);
      form.dispatchEvent(new CustomEvent('nova-preview-values', {detail:model.previewValues}));
      renderField();
      renderSeo();
      renderRepairs();
      save.disabled = false;
      status.textContent = savedLayoutStatus();
    } catch (error) {
      if (active === identity && (seq === ticket || previous?.busy)) {
        status.textContent = error.message || 'Could not load or save the layout. Retry or check your access.';
        reload.hidden = false;
      }
    } finally {
      if (previous) previous.busy = false;
      if (active === identity && (seq === ticket || previous)) {
        save.disabled = !model || Boolean(model.conflict);
        form.querySelector('[data-rule-inputs]').disabled = !model || model.conflict;
      }
    }
  }
  required.onchange = purpose.onchange = edit;
  templateInstructions.oninput = () => {
    if (!model) return;
    model.templateInstructions = templateInstructions.value;
    updateEditStatus();
  };
  label.oninput = instructions.oninput = edit;
  field.addEventListener('change', renderField);
  entry.addEventListener('change', () => { model = null; search.value = ''; filter.value = ''; renderOverview(); load(); });
  form.addEventListener('nova-rules-open', () => load());
  shell.addEventListener('nova-layout-owner',event => {
    if (!event.detail || owner === event.detail) return;
    owner = event.detail;
    ticket++;
    active = scope();
    model = null;
    renderOverview();
    load();
  });
  save.onclick = () => load('saveLayout');
  const sync = form.querySelector('[data-sync-layout]');
  async function synchronize(prefix) {
    if (!model?.revision || model.differentExample || model.conflict || model.busy || model.edited || Object.keys(model.changes).length || Object.keys(model.repairs).length) {
      status.textContent = 'Save this layout before synchronizing it.';
      return;
    }
    const missing = missingFields();
    if (missing.length) {
      status.textContent = 'Move or remove the missing field rules and save the layout before syncing.';
      focusRepair(missing[0]);
      return;
    }
    const identity = scope();
    const data = new FormData(form);
    data.set('operation','sync');
    if (prefix) data.set('syncPrefix',prefix);
    data.set('revision',String(model.revision));
    data.set('layoutOwner',model.layoutOwner);
    data.set('contentType',type.value);
    if (form.dataset.ruleAction) data.set('action',form.dataset.ruleAction);
    sync.disabled = sectionSync.disabled = true;
    status.textContent = 'Synchronizing the saved layout…';
    try {
      const {response,result} = await requestLayout(data);
      if (!response.ok || !result?.template_id) throw Error(result?.error || 'Could not synchronize the layout.');
      if (scope() === identity) {
        status.textContent = 'Synchronized layout revision ' + result.layout_revision + ' · Template revision ' + result.template_revision;
        if (prefix) status.textContent += ' · ' + prefix;
        if (result.exampleCaptured === false) status.textContent += '. This layout contains fields that Craft duplicates from the live entry. Keep the example available for deliveries.';
      }
    } catch (error) {
      if (scope() === identity) status.textContent = error.message;
    } finally { sync.disabled = sectionSync.disabled = false; }
  }
  sync.onclick = () => synchronize();
  sectionSync.onclick = () => { if (model?.sectionPrefix) synchronize(model.sectionPrefix); };
  reload.onclick = () => {
    if (model?.edited && !confirm('Discard unsaved changes and reload the saved layout?')) return;
    load('reload');
  };
}

function previewRegion(doc) {
  if (!doc) return null;
  const main = doc.querySelector('main, [role="main"]');
  if (main) return main;
  const articles = [...doc.querySelectorAll('article')].filter(article =>
    !article.parentElement?.closest('article,nav,aside,footer,[role="navigation"],[role="dialog"],[hidden],[aria-hidden="true"]')
    && article.getClientRects().length);
  return articles.length === 1 ? articles[0] : null;
}

function preparePreviewContent(doc) {
  const main = previewRegion(doc);
  if (!main) return;
  const excluded = 'nav,footer,[role="navigation"],[role="dialog"],[hidden],[aria-hidden="true"]';
  function imageUrl(raw) {
    if (!raw?.trim()) return '';
    try {
      const url = new URL(raw,doc.baseURI);
      if (url.username || url.password) return '';
      if (url.protocol === 'https:' || (url.protocol === 'http:' && url.origin === location.origin)) return url.href;
      return /^data:image\/(?:png|jpeg|gif|webp|avif);base64,/i.test(raw) ? raw : '';
    } catch { return ''; }
  }
  for (const details of main.querySelectorAll('details')) {
    if (details.closest(excluded)) continue;
    // A shared name otherwise closes the previous panel as each one opens.
    details.removeAttribute('name');
    details.open = true;
    const summary = details.querySelector(':scope > summary[aria-expanded]');
    if (summary) summary.setAttribute('aria-expanded','true');
  }
  for (const node of main.querySelectorAll('picture > source, img')) {
    if (node.closest(excluded)) continue;
    const rawSet = node.dataset.srcset || node.dataset.lazySrcset;
    let hasSet = false;
    if (rawSet) {
      const candidates = rawSet.split(',').map(item => item.trim().split(/\s+/));
      if (candidates.every(([src,size,...rest]) => imageUrl(src) && !rest.length && (!size || /^(?:[1-9]\d*w|(?:\d+(?:\.\d+)?|\.\d+)x)$/.test(size)))) {
        node.srcset = rawSet;
        hasSet = true;
      }
    }
    if (node.localName !== 'img') continue;
    const src = imageUrl(node.dataset.src) || imageUrl(node.dataset.lazySrc);
    if (src) {
      if (!hasSet && /^data:image\//i.test(node.getAttribute('srcset') || '')) node.removeAttribute('srcset');
      node.src = src;
    }
    if (src || hasSet || node.loading === 'lazy') node.loading = 'eager';
  }
}

function setupExampleSearch(form,entry) {
  const search = form.querySelector('[data-example-search]');
  const input = search.querySelector('input');
  const button = search.querySelector('button');
  const status = search.querySelector('[role=status]');
  const results = search.querySelector('select');
  let revision = 0;
  input.addEventListener('input',() => {
    revision++;
    results.hidden = true;
    status.textContent = '';
    button.disabled = false;
  });
  results.addEventListener('change',() => {
    const match = results.selectedOptions[0];
    if (!match?.value) return;
    if (![...entry.options].some(option => option.value === match.value)) entry.add(match.cloneNode(true));
    entry.value = match.value;
    entry.dispatchEvent(new Event('change',{bubbles:true}));
  });
  async function findExamples() {
    const query = input.value.trim();
    if (!query || button.disabled) return;
    const ticket = ++revision;
    button.disabled = true;
    results.hidden = true;
    status.textContent = 'Searching…';
    try {
      const data = new FormData();
      data.set(Craft.csrfTokenName,Craft.csrfTokenValue);
      data.set('action','nova/draft/examples');
      data.set('sectionId',search.dataset.section);
      data.set('typeId',search.dataset.typeId);
      data.set('siteId',form.elements.siteId.value);
      data.set('query',query);
      const response = await fetch(form.dataset.ruleUrl,{method:'POST',body:data,headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
      if (!response.ok) throw Error('Could not search entries. Please retry.');
      const {entries,more} = await response.json();
      if (ticket !== revision || query !== input.value.trim()) return;
      results.replaceChildren(new Option('Choose a matching entry',''));
      for (const item of entries) {
        const option = new Option(item.label ?? item.title,item.id);
        option.dataset.url = item.url || '';
        results.add(option);
      }
      results.hidden = !entries.length;
      status.textContent = more ? 'Showing 50 matches. Refine your search or choose an example.' :
        entries.length ? entries.length + (entries.length === 1 ? ' match.' : ' matches.') : 'No matching entries in this destination.';
      if (entries.length) results.focus();
    } catch {
      if (ticket === revision) status.textContent = 'Could not search entries. Please retry.';
    } finally {
      if (ticket === revision) button.disabled = false;
    }
  }
  button.addEventListener('click',findExamples);
  input.addEventListener('keydown',event => {
    if (event.key === 'Enter') { event.preventDefault(); findExamples(); }
  });
}

function setupExampleFrame(form, frame, status, resize, onReady) {
  let link = form.querySelector('[data-category-link]');
  if (!link) {
    link = document.createElement('a');
    link.textContent = 'Open example ↗';
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    form.querySelector('.nova-toolbar').append(link);
  }
  link.hidden = true;
  const retry = document.createElement('button');
  retry.type = 'button';
  retry.className = 'nova-button-text';
  retry.textContent = 'Retry preview';
  retry.hidden = true;
  status.after(retry);
  let timer;
  let requested = null;
  let ready = false;

  function open(source, emptyMessage = '') {
    clearTimeout(timer);
    ready = false;
    requested = null;
    retry.hidden = true;
    if (source) {
      try { requested = new URL(source,location.href); } catch { /* Invalid native URL. */ }
    }
    if (requested && (!['https:','http:'].includes(requested.protocol) || requested.username || requested.password)) requested = null;
    link.hidden = !requested;
    if (requested) link.href = requested.href;
    else link.removeAttribute('href');
    if (!requested || requested.origin !== location.origin) {
      frame.hidden = true;
      frame.removeAttribute('src');
      resize();
      status.textContent = requested ? 'Open the example on its own site and choose fields from the field list.' : emptyMessage;
      return;
    }
    frame.hidden = false;
    resize();
    status.textContent = 'Loading the selected page…';
    timer = setTimeout(() => {
      retry.hidden = false;
      status.textContent = 'The example is taking longer to load. You can continue mapping from the field list.';
    },15000);
    frame.src = requested.href;
  }
  retry.addEventListener('click',() => open(requested));
  frame.addEventListener('load',() => {
    if (frame.hidden || !requested) return;
    const doc = frame.contentDocument;
    if (doc?.URL === 'about:blank') return;
    clearTimeout(timer);
    const httpStatus = doc?.defaultView?.performance.getEntriesByType('navigation')[0]?.responseStatus;
    if (!doc?.body || !/^https?:/i.test(doc.URL) || httpStatus >= 400) {
      frame.hidden = true;
      resize();
      retry.hidden = false;
      status.textContent = httpStatus >= 400
        ? 'The example returned HTTP ' + httpStatus + '. You can continue mapping from the field list.'
        : 'The example could not be displayed here. Open it separately or continue mapping from the field list.';
      return;
    }
    ready = true;
    retry.hidden = true;
    resize();
    onReady(doc);
  });
  return {open, isReady:() => ready};
}

function setup(form) {
  setupRules(form);
  const entry = form.querySelector('[name="entryId"], [name="entry"], [name="page_id"]');
  setupExampleSearch(form,entry);
  const field = form.elements.field;
  const frame = form.querySelector('iframe');
  const viewport = frame.parentElement;
  const sizes = [...form.querySelectorAll('[data-preview-size]')];
  let mobile = false;
  function resizePreview() {
    const width = mobile ? 390 : 1440;
    const height = mobile ? 760 : 900;
    const available = viewport.clientWidth;
    const scale = Math.min(1, available / width);
    frame.style.width = width + 'px';
    frame.style.height = height + 'px';
    frame.style.left = (available - width * scale) / 2 + 'px';
    frame.style.transform = 'scale(' + scale + ')';
    viewport.style.height = (frame.hidden ? 0 : Math.ceil(height * scale)) + 'px';
  }
  for (const button of sizes) button.addEventListener('click', () => {
    mobile = button.dataset.previewSize === 'mobile';
    sizes.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
    resizePreview();
    selectTarget();
  });
  new ResizeObserver(resizePreview).observe(viewport);

  const status = form.querySelector('.nova-status');
  const preview = setupExampleFrame(form,frame,status,resizePreview,bindPreview);
  let restore = () => {};
  let previewStates = {};
  form.addEventListener('nova-preview-states',event => {
    previewStates = event.detail;
    selectTarget(false);
  });
  form.addEventListener('submit', event => event.preventDefault());

  let values = {};
  let valuesLoaded = false;
  let pendingTarget = null;
  form.addEventListener('nova-preview-values', event => {
    values = event.detail || {};
    valuesLoaded = true;
    selectTarget();
    if (pendingTarget?.ownerDocument === frame.contentDocument) pendingTarget.click();
    pendingTarget = null;
  });

  // Prefer explicit theme markers. Otherwise match one native value to one visible text block.
  function targets(region) {
    const byHandle = new Map();
    if (!region) return byHandle;
    for (const node of region.querySelectorAll('[data-nova-field]')) {
      if (node.closest('[hidden],[aria-hidden="true"]') || (node.checkVisibility ? !node.checkVisibility({visibilityProperty:true}) : !node.getClientRects().length)) continue;
      const handle = node.dataset.novaField;
      if (!byHandle.has(handle)) byHandle.set(handle, []);
      byHandle.get(handle).push(node);
    }
    const normalize = text => text.trim().replace(/\s+/g, ' ');
    const marked = new Set(byHandle.keys());
    const owners = new Map();
    const urls = new Map();
    const relations = new Map();
    const assets = new Map();
    const relationKey = (href,title) => JSON.stringify([href,normalize(title)]);
    const linkFields = new Set([...field.options].filter(option => option.dataset.valueType === 'url').map(option => option.value));
    const emailFields = new Set([...field.options].filter(option => option.dataset.valueType === 'email').map(option => option.value));
    const richIndex = new Map();
    const articles = new Map();
    for (const [handle, value] of Object.entries(values)) {
      if (typeof value?.formattedText === 'string') {
        const text = normalize(value.formattedText);
        articles.set(text,articles.has(text) ? null : handle);
        continue;
      }
      if (handle.startsWith('rich:')) {
        const [,parent,kind] = handle.split(':');
        if (kind === 'alt' || kind === 'src') {
          if (!richIndex.has('img')) {
            const index = new Map();
            for (const node of region.querySelectorAll('img')) {
              if (!node.getClientRects().length || node.closest('nav,footer,[hidden],[aria-hidden="true"]')) continue;
              if (!index.has(node.alt)) index.set(node.alt,[]);
              index.get(node.alt).push(node);
            }
            richIndex.set('img',index);
          }
          const matches = (richIndex.get('img').get(value.alt) || []).filter(node=>{
            const marker = node.closest('[data-nova-field]');
            return !marker || marker.dataset.novaField === parent;
          });
          let url;
          try { url = new URL(value.src,region.ownerDocument.baseURI).href; } catch { /* A native reference can resolve in the template. */ }
          const exact = matches.filter(node=>node.src === url);
          if (exact.length === 1) byHandle.set(handle,exact);
          else if (!exact.length && value.alt && matches.length === 1) byHandle.set(handle,matches);
          continue;
        }
        const run = kind.startsWith('run-');
        const tag = kind === 'href' ? 'a' : run ? kind.slice(4) : kind;
        if (!/^(h[1-6]|p|li|strong|em|a|figcaption|th|td)$/.test(tag)) continue;
        if (!richIndex.has(kind)) {
          const index = new Map();
          for (const node of region.querySelectorAll(tag)) {
            if (node.closest('nav,footer,[hidden],[aria-hidden="true"]') || !node.getClientRects().length) continue;
            if (run) {
              if (![...node.children].some(child => !child.hasAttribute('data-nova-preview-run'))) continue;
              for (const child of [...node.childNodes]) {
                let span = child;
                if (child.nodeType === 3 && normalize(child.textContent)) {
                  span = node.ownerDocument.createElement('span');
                  span.dataset.novaPreviewRun = '';
                  child.replaceWith(span);
                  span.append(child);
                } else if (!child.hasAttribute?.('data-nova-preview-run')) continue;
                const key = normalize(span.textContent);
                if (!index.has(key)) index.set(key,[]);
                index.get(key).push(span);
              }
            } else if (kind === 'href' || !node.childElementCount) {
              const key = kind === 'href' ? node.href : normalize(node.textContent);
              if (!index.has(key)) index.set(key,[]);
              index.get(key).push(node);
            }
          }
          richIndex.set(kind,index);
        }
        let sample = normalize(value);
        if (kind === 'href') {
          try { sample = new URL(value,region.ownerDocument.baseURI).href; } catch { continue; }
        }
        const matches = (richIndex.get(kind).get(sample) || []).filter(node=>{
          const marker = node.closest('[data-nova-field]');
          return !marker || marker.dataset.novaField === parent;
        });
        if (matches.length === 1) byHandle.set(handle,matches);
        continue;
      }
      if (Array.isArray(value)) {
        if (!marked.has(handle)) for (const related of value) {
          if (related.asset) {
            const url = new URL(related.url,region.ownerDocument.baseURI).href;
            assets.set(url,assets.has(url) ? null : handle);
            continue;
          }
          const key = relationKey(related.url,related.title || '');
          relations.set(key,relations.has(key) ? null : handle);
        }
        continue;
      }
      if (handle.startsWith('label:')) {
        if (marked.has(handle)) continue;
        const parent = handle.slice(6);
        let href;
        try { href = new URL(value.url, region.ownerDocument.baseURI).href; }
        catch { continue; }
        const links = [...region.querySelectorAll('a[href]')].filter(node => {
          const marker = node.closest('[data-nova-field]');
          return (!marker || marker.dataset.novaField === parent) && node.href === href &&
            !node.closest('nav,footer,[hidden],[aria-hidden="true"]') && node.getClientRects().length &&
            normalize(node.textContent) === normalize(value.text);
        });
        if (links.length === 1) byHandle.set(handle,links);
        continue;
      }
      if (/^(seo|meta)_?(title|description)$/i.test(handle)) continue;
      if (emailFields.has(handle)) {
        const href = /^mailto:/i.test(value) ? new URL(value).href : 'mailto:' + value;
        urls.set(href,urls.has(href) ? null : handle);
      }
      if (linkFields.has(handle)) {
        try {
          const href = new URL(value, region.ownerDocument.baseURI).href;
          urls.set(href, urls.has(href) ? null : handle);
        } catch { /* The native link may refer to a CMS object. */ }
        continue;
      }
      const text = normalize(value);
      owners.set(text, owners.has(text) ? null : handle);
    }
    if (articles.size) {
      const matches = new Map();
      for (const node of region.querySelectorAll('article,section,div,p')) {
        if (node.closest('[data-nova-field],nav,footer,[hidden],[aria-hidden="true"]') || !node.getClientRects().length) continue;
        const handle = articles.get(normalize(node.textContent));
        if (!handle || marked.has(handle)) continue;
        const other = matches.get(handle);
        if (!matches.has(handle) || other?.contains(node)) matches.set(handle,node);
        else matches.set(handle,null);
      }
      for (const [handle,node] of matches) if (node) byHandle.set(handle,[node]);
    }
    for (const node of region.querySelectorAll('h1,h2,h3,h4,h5,h6,p,li,dt,dd,blockquote,figcaption,summary')) {
      if (node.closest('[data-nova-field],nav,footer,[hidden],[aria-hidden="true"]') ||
          node.querySelector('[data-nova-field],p,li,blockquote') || (node.checkVisibility ? !node.checkVisibility({visibilityProperty:true}) : !node.getClientRects().length)) continue;
      const handle = owners.get(normalize(node.textContent));
      if (!handle || marked.has(handle)) continue;
      if (emailFields.has(handle) && [...node.querySelectorAll('a[href]')].some(link => urls.get(link.href) === handle)) continue;
      if (!byHandle.has(handle)) byHandle.set(handle, []);
      byHandle.get(handle).push(node);
    }
    const relationLinks = new Map();
    for (const node of region.querySelectorAll('a[href]')) {
      if (node.closest('[data-nova-field],nav,footer,[hidden],[aria-hidden="true"]') || !node.getClientRects().length) continue;
      const key = relationKey(node.href,node.textContent);
      if (relations.get(key)) relationLinks.set(key,relationLinks.has(key) ? null : node);
      const handle = urls.get(node.href);
      if (!handle || marked.has(handle)) continue;
      if (!byHandle.has(handle)) byHandle.set(handle, []);
      byHandle.get(handle).push(node);
    }
    // Multiple occurrences are trustworthy only when the template identifies the field.
    for (const [handle,nodes] of byHandle) {
      if (nodes.length > 1 && !marked.has(handle)) byHandle.delete(handle);
    }
    const images = new Map();
    for (const node of region.querySelectorAll('img[src]')) {
      if (node.closest('[data-nova-field],nav,footer,[hidden],[aria-hidden="true"]') || !node.getClientRects().length) continue;
      if (assets.get(node.src)) images.set(node.src,images.has(node.src) ? null : node);
    }
    for (const [url,node] of images) {
      if (!node) continue;
      const handle = assets.get(url);
      if (!byHandle.has(handle)) byHandle.set(handle,[]);
      byHandle.get(handle).push(node);
    }
    for (const [key,node] of relationLinks) {
      if (!node) continue;
      const handle = relations.get(key);
      if (!byHandle.has(handle)) byHandle.set(handle,[]);
      byHandle.get(handle).push(node);
    }
    return byHandle;
  }

  const choices = document.createElement('fieldset');
  choices.className = 'nova-preview-choices';
  choices.hidden = true;
  const legend = document.createElement('legend');
  legend.textContent = 'Fields at this location';
  choices.append(legend);
  form.querySelector('[data-rule-inputs]').prepend(choices);

  function showChoices(handles) {
    choices.replaceChildren(legend);
    const available = [...field.options].filter(option => handles.includes(option.value));
    choices.hidden = available.length < 2;
    if (choices.hidden) return;
    for (const option of available) {
      const button = document.createElement('button');
      button.type = 'button';
      button.value = option.value;
      button.textContent = option.textContent.trim();
      button.append(document.createElement('small'));
      choices.append(button);
    }
  }
  choices.addEventListener('click',event => {
    const button = event.target.closest('button');
    if (!button) return;
    field.value = button.value;
    field.dispatchEvent(new Event('change'));
  });

  function selectTarget(reveal = true) {
    if (!choices.hidden && ![...choices.querySelectorAll('button')].some(button => button.value === field.value)) showChoices([]);
    for (const button of choices.querySelectorAll('button')) {
      button.setAttribute('aria-pressed',String(button.value === field.value));
      const state = previewStates[button.value];
      button.lastElementChild.textContent = state === 'mapped' ? ' · Mapped' : state === 'omit' ? ' · Omitted' : '';
    }

    restore();
    restore = () => {};
    if (!preview.isReady()) return;
    const region = previewRegion(frame.contentDocument);
    const inventory = targets(region);
    const matches = inventory.get(field.value);
    const marked = new Map();
    for (const [handle,nodes] of inventory) {
      const state = previewStates[handle];
      if (!state) continue;
      for (const node of nodes) {
        const previous = marked.get(node);
        if (!previous || previous === 'unmapped') marked.set(node,state);
        else if (state !== 'unmapped' && state !== previous) marked.set(node,'mixed');
      }
    }
    if (region && !region.ownerDocument.querySelector('style[data-nova-preview-styles]')) {
      const style = region.ownerDocument.createElement('style');
      style.dataset.novaPreviewStyles = '';
      style.textContent = `
        [data-nova-preview-mark] { cursor:crosshair!important; outline-offset:2px!important }
        [data-nova-preview-mark="unmapped"] { outline:1px dashed #8511d9!important }
        [data-nova-preview-mark="mapped"] { outline:2px solid #2e9e50!important }
        [data-nova-preview-mark="omit"] { outline:2px dashed #b42318!important; opacity:.5!important }
        [data-nova-preview-mark="mixed"] { outline:3px double #875d00!important }
        [data-nova-preview-mark]:hover:not([data-nova-preview-mark="selected"]) { outline:2px dashed #8511d9!important; outline-offset:3px!important }
        [data-nova-preview-mark="selected"] { outline:3px solid #8511d9!important; outline-offset:4px!important }`;
      region.ownerDocument.head.append(style);
    }
    for (const node of matches || []) marked.set(node,'selected');
    form.querySelector('[data-preview-mixed]').hidden = ![...marked.values()].includes('mixed');
    for (const [node,state] of marked) node.dataset.novaPreviewMark = state;
    restore = () => { for (const node of marked.keys()) delete node.dataset.novaPreviewMark; };
    if (region && !region.dataset.novaBound) {
      region.dataset.novaBound = 'true';
      region.addEventListener('click', event => {
        event.preventDefault();
        if (!valuesLoaded && form.closest('[data-nova-wizard]').dataset.step === '3') {
          pendingTarget = event.target;
          status.textContent = 'Loading fields for this entry…';
          return;
        }
        const marker = event.target.closest('[data-nova-field]');
        const inventory = [...targets(region)];
        const rich = inventory.filter(([handle,nodes])=>handle.startsWith('rich:') && (nodes.includes(event.target) || (handle.includes(':href:') && nodes.includes(event.target.closest('a')))));
        const parents = rich.length ? inventory.filter(([handle,nodes])=>values[handle]?.formattedText && nodes.some(node=>node.contains(event.target))) : [];
        const alternatives = rich.length ? [...rich,...parents] : inventory.filter(([handle,nodes]) =>
          nodes.some(node => marker ? node === marker : node.contains(event.target)));
        showChoices(alternatives.map(([handle]) => handle));
        if (rich.length > 1 && rich.some(([handle])=>/^rich:[^:]+:(href|src):/.test(handle))) {
          const index = rich.findIndex(([handle])=>handle === field.value);
          const initial = rich.find(([handle])=>/^rich:[^:]+:alt:/.test(handle));
          const chosen = index < 0 && initial ? initial : rich[(index+1) % rich.length];
          rich.splice(0,rich.length,chosen);
        }
        const candidates = rich.length ? rich : alternatives;
        if (candidates.length === 2) {
          const label = candidates.find(([handle]) => handle.startsWith('label:'));
          const destination = label && candidates.find(([handle]) => handle === label[0].slice(6));
          if (destination) candidates.splice(candidates.indexOf(field.value === destination[0] ? destination : label),1);
        }
        if (!candidates.length) {
          status.textContent = 'This part of the template has no unique entry field. Choose a destination from the field list.';
          return;
        }
        const handle = candidates[0][0];
        if (![...field.options].some(option => option.value === handle)) return;
        field.value = handle;
        field.dispatchEvent(new Event('change'));
      });
    }
    if (matches?.length) {
      const label = field.selectedOptions[0].textContent.trim();
      status.textContent = 'Highlighted ' + label + (matches.length > 1 ? ' in ' + matches.length + ' places.' : '.');
      const isLabel = field.value.startsWith('label:');
      const paired = inventory.get(isLabel ? field.value.slice(6) : 'label:'+field.value);
      if (paired?.some(node => matches.includes(node))) {
        status.textContent += isLabel ? ' Click the link again to select its destination.' : ' Click the link again to select its text.';
      }
      const inView = matches.some(node => {
        const rect = node.getBoundingClientRect();
        return rect.bottom > 0 && rect.top < frame.clientHeight - 40;
      });
      if (reveal && !inView) frame.contentWindow.scrollBy(0, matches[0].getBoundingClientRect().top - 32);
    } else {
      status.textContent = region
        ? 'This field has no unique visible target on the example page. Use the field list to configure its mapping.'
        : 'This template has no main content region. Choose a field from the field list.';
    }
  }

  function load() {
    showChoices([]);
    restore();
    restore = () => {};
    const url = entry.selectedOptions[0]?.dataset.url;
    preview.open(url,entry.value ? 'This example has no preview URL. Choose fields from the field list.' : 'Choose an example to preview its layout.');
  }

  entry.addEventListener('change', () => { values = {}; valuesLoaded = false; pendingTarget = null; }, true);
  entry.addEventListener('change', load);
  field.addEventListener('change', selectTarget);
  function bindPreview(doc) {
    preparePreviewContent(doc);
    // Keep selection events bubbling to the field picker while suppressing default navigation anywhere in the frame.
    doc.addEventListener('click', event => {
      if (event.target.closest?.('a[href],area[href]')) event.preventDefault();
    }, true);
    doc.addEventListener('auxclick', event => event.preventDefault(), true);
    doc.addEventListener('submit', event => event.preventDefault(), true);
    selectTarget();
  }
  form.addEventListener('nova-preview-open', load, {once:true});
}
  const shells = new WeakSet();
  function initialize() {
    for (const shell of document.querySelectorAll('[data-nova-wizard]')) {
      if (shells.has(shell)) continue;
      shells.add(shell);
      shell.querySelectorAll('[data-nova-preview]').forEach(setup);
      setupWizard(shell);
    }
  }
  initialize();
  new MutationObserver(initialize).observe(document.body, {childList:true, subtree:true});
})();

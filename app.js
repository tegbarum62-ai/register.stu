const API_URL = 'api.php';

async function api(action, options = {}) {
  const headers = { Accept: 'application/json', ...(options.headers || {}) };
  if (options.body instanceof FormData) {
    const data = Object.fromEntries(options.body.entries());
    headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(data);
  } else if (typeof options.body === 'string') {
    headers['Content-Type'] = 'application/json';
  }
  if (options.method && options.method !== 'GET') {
    headers['X-CSRF-Token'] = await csrfToken();
  }
  const url = new URL(`${API_URL}?action=${encodeURIComponent(action)}`, window.location.href);
  Object.entries(options.query || {}).forEach(([key, value]) => url.searchParams.set(key, value));
  const response = await fetch(url, {
    ...options,
    headers,
    credentials: 'same-origin'
  });
  let payload;
  try {
    payload = await response.json();
  } catch {
    throw new Error('The server returned an invalid response. Make sure PHP is running and try again.');
  }
  if (!payload || typeof payload !== 'object') {
    throw new Error('The server returned an invalid response. Make sure PHP is running and try again.');
  }
  if (!response.ok) throw new Error(payload.error || 'The request could not be completed.');
  if (action === 'login') {
    csrfPromise = null;
    await csrfToken();
  }
  return payload;
}

let csrfPromise;
function csrfToken() {
  if (!csrfPromise) {
    csrfPromise = fetch(`${API_URL}?action=csrf`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(async response => {
        let data;
        try {
          data = await response.json();
        } catch {
          throw new Error('Could not start a secure session. Make sure PHP is running and try again.');
        }
        if (!response.ok || !data || !data.token) throw new Error(data?.error || 'Could not start a secure session.');
        return data.token;
      }).catch(error => {
        csrfPromise = null;
        throw error;
      });
  }
  return csrfPromise;
}

const escapeHTML = value => String(value ?? '').replace(/[&<>"']/g, char => ({
  '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
}[char]));
const dateText = value => value ? new Date(`${value}T00:00:00`).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) : '—';
const statusClass = status => `status-${String(status || '').toLowerCase()}`;
const statusPill = status => `<span class="status-pill ${statusClass(status)}">${escapeHTML(status || 'Unknown')}</span>`;

function showMessage(element, message, type = '') {
  if (!element) return;
  element.textContent = message;
  element.className = `form-message${type ? ` ${type}` : ''}`;
}

function messageFor(form) {
  return form.querySelector('.form-message') || form.parentElement.querySelector('.form-message');
}

async function loadOptions() {
  const departmentSelects = [...document.querySelectorAll('[data-departments]')];
  const yearSelects = [...document.querySelectorAll('[data-years]')];
  if (departmentSelects.length) {
    try {
      const { departments } = await api('departments');
      if (!Array.isArray(departments)) throw new Error('Department data is unavailable. Check the PHP backend.');
      departmentSelects.forEach(select => {
        const current = select.value;
        select.replaceChildren(new Option('Select department', ''));
        departments.forEach(dept => select.add(new Option(dept.name, dept.id)));
        if (current) select.value = current;
        if (!departments.length) select.replaceChildren(new Option('No departments are configured', ''));
      });
    } catch (error) {
      departmentSelects.forEach(select => select.replaceChildren(new Option('Could not load departments', '')));
      departmentSelects.forEach(select => showMessage(select.closest('form')?.querySelector('.form-message'), error.message, 'error'));
    }
  }
  if (yearSelects.length) {
    try {
      const { academic_years: years } = await api('academic-years');
      if (!Array.isArray(years)) throw new Error('Academic-year data is unavailable. Check the PHP backend.');
      yearSelects.forEach(select => {
        select.replaceChildren(new Option('Select academic year', ''));
        years.forEach(year => {
          const option = new Option(`${year.name}${Number(year.is_active) ? ' · Open for registration' : ' · Closed'}`, year.id);
          option.disabled = !Number(year.is_active);
          select.add(option);
        });
        if (!years.length) select.replaceChildren(new Option('No academic years are configured', ''));
      });
    } catch (error) {
      yearSelects.forEach(select => select.replaceChildren(new Option('Could not load academic years', '')));
      yearSelects.forEach(select => showMessage(select.closest('form')?.querySelector('.form-message'), error.message, 'error'));
    }
  }
}

function values(form) {
  return Object.fromEntries(new FormData(form).entries());
}

function bindForm(name, handler) {
  const form = document.querySelector(`[data-form="${name}"]`);
  if (!form) return;
  form.addEventListener('submit', async event => {
    event.preventDefault();
    const message = messageFor(form);
    showMessage(message, '');
    const submit = form.querySelector('[type="submit"]');
    if (submit) submit.disabled = true;
    try {
      await handler(form);
    } catch (error) {
      showMessage(message, error.message, 'error');
    } finally {
      if (submit) submit.disabled = false;
    }
  });
}

function goForRole(role) {
  window.location.assign(role === 'admin' ? 'admin.html' : 'dashboard.html');
}

bindForm('login', async form => {
  const result = await api('login', { method: 'POST', body: new FormData(form) });
  goForRole(result.user.role);
});

bindForm('register', async form => {
  const data = values(form);
  if (data.password !== data.password_confirmation) throw new Error('The passwords do not match.');
  const result = await api('register', { method: 'POST', body: new FormData(form) });
  form.reset();
  showMessage(messageFor(form), `Application submitted. Your reference number is ${result.reference}. Save it for your records. Sign in with your email and password to check your application status.`, 'info');
  window.scrollTo({ top: 0, behavior: 'smooth' });
});

bindForm('renewal', async form => {
  const result = await api('login', { method: 'POST', body: new FormData(form) });
  if (result.user.role !== 'student') throw new Error('Annual registration is available to student accounts only.');
  const year = form.elements.academic_year_id.value;
  const renewal = await api('renew', { method: 'POST', body: JSON.stringify({ academic_year_id: year }) });
  sessionStorage.setItem('renewal-notice', renewal.message);
  window.location.assign('dashboard.html');
});

bindForm('department', async form => {
  await api('admin/department-create', { method: 'POST', body: new FormData(form) });
  form.reset();
  showMessage(messageFor(form), 'Department added.', '');
  await refreshAdmin();
  await loadOptions();
});

bindForm('academic-year', async form => {
  await api('admin/academic-year-create', { method: 'POST', body: new FormData(form) });
  form.reset();
  showMessage(messageFor(form), 'Academic year added.', '');
  await refreshAdmin();
  await loadOptions();
});

bindForm('student-search', async form => {
  await loadStudents(form.elements.q.value);
});

bindForm('student-edit', async form => {
  await api('admin/student-update', { method: 'POST', body: new FormData(form) });
  document.querySelector('[data-edit-dialog]').close();
  await loadStudents(document.querySelector('[data-form="student-search"]')?.elements.q.value || '');
  const pageMessage = document.querySelector('.page-message');
  showMessage(pageMessage, 'Student record updated.');
});

document.querySelectorAll('[data-logout]').forEach(button => button.addEventListener('click', async () => {
  try {
    await api('logout', { method: 'POST', body: '{}' });
    window.location.assign('login.html');
  } catch (error) {
    showMessage(document.querySelector('.page-message'), error.message, 'error');
  }
}));

document.querySelector('[data-close-dialog]')?.addEventListener('click', () => document.querySelector('[data-edit-dialog]').close());
document.querySelector('[data-report]')?.addEventListener('click', async event => {
  const button = event.currentTarget;
  button.disabled = true;
  try {
    const response = await fetch(`${API_URL}?action=admin/report`, { credentials: 'same-origin', headers: { Accept: 'text/csv' } });
    if (!response.ok) {
      const data = await response.json();
      throw new Error(data.error || 'Could not create the report.');
    }
    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = 'dbu-registration-report.csv';
    link.click();
    URL.revokeObjectURL(url);
  } catch (error) {
    showMessage(document.querySelector('.page-message'), error.message, 'error');
  } finally {
    button.disabled = false;
  }
});

document.querySelector('.nav-toggle')?.addEventListener('click', event => {
  const nav = document.querySelector('.main-nav');
  const isOpen = nav.classList.toggle('open');
  event.currentTarget.setAttribute('aria-expanded', String(isOpen));
});

async function loadStudentDashboard() {
  const data = await api('dashboard');
  const student = data.student;
  document.querySelector('[data-student-name]').textContent = student.first_name;
  document.querySelector('[data-renew-link]').hidden = student.status !== 'approved';
  document.querySelector('[data-renewal-unavailable]').hidden = student.status === 'approved';
  document.querySelector('[data-profile-name]').textContent = `${student.first_name} ${student.last_name}`;
  document.querySelector('[data-profile-email]').textContent = student.email;
  document.querySelector('[data-profile-id]').textContent = student.student_id || 'Pending assignment';
  document.querySelector('[data-initials]').textContent = `${student.first_name[0] || ''}${student.last_name[0] || ''}`.toUpperCase();
  document.querySelector('[data-profile-department]').textContent = student.department;
  document.querySelector('[data-profile-gender]').textContent = student.gender;
  document.querySelector('[data-profile-dob]').textContent = dateText(student.date_of_birth);
  document.querySelector('[data-profile-phone]').textContent = student.phone;
  document.querySelector('[data-profile-address]').textContent = student.address;
  document.querySelector('[data-profile-status]').innerHTML = statusPill(student.status);
  const rows = document.querySelector('[data-renewal-rows]');
  rows.innerHTML = data.renewals.length ? data.renewals.map(item => `<tr><td>${escapeHTML(item.academic_year)}</td><td>${escapeHTML(dateText(item.submitted_at.slice(0, 10)))}</td><td>${statusPill(item.status)}</td></tr>`).join('') : '<tr><td colspan="3" class="empty-state">No annual registrations submitted yet.</td></tr>';
  const notice = sessionStorage.getItem('renewal-notice');
  if (notice) {
    showMessage(document.querySelector('.page-message'), notice);
    sessionStorage.removeItem('renewal-notice');
  }
}

async function requireRole(role) {
  try {
    const { user } = await api('me');
    if (!user || user.role !== role) {
      window.location.replace('login.html');
      return false;
    }
    return true;
  } catch {
    window.location.replace('login.html');
    return false;
  }
}

async function adminAction(action, id, status) {
  try {
    await api(action, { method: 'POST', body: JSON.stringify({ id, status }) });
    await refreshAdmin();
    const pageMessage = document.querySelector('.page-message');
    showMessage(pageMessage, `Request ${status}.`);
  } catch (error) {
    showMessage(document.querySelector('.page-message'), error.message, 'error');
  }
}

async function refreshAdmin() {
  try {
    const [summary, pending, renewals, departments, years] = await Promise.all([
      api('admin/summary'), api('admin/applications'), api('admin/renewals'),
      api('departments'), api('academic-years')
    ]);
    document.querySelector('[data-stat="students"]').textContent = summary.total_students;
    document.querySelector('[data-stat="departments"]').textContent = summary.total_departments;
    document.querySelector('[data-stat="applications"]').textContent = summary.pending_applications;
    document.querySelector('[data-stat="renewals"]').textContent = summary.pending_renewals;
    const appRows = document.querySelector('[data-application-rows]');
    appRows.innerHTML = pending.applications.length ? pending.applications.map(item => `<tr><td><strong>${escapeHTML(item.first_name)} ${escapeHTML(item.last_name)}</strong><br><span class="muted">${escapeHTML(item.email)}</span></td><td>${escapeHTML(item.department)}</td><td>${escapeHTML(dateText(item.created_at.slice(0, 10)))}</td><td><div class="action-group"><button class="button-action button-approve" data-review-application="${item.id}" data-status="approved">Approve</button><button class="button-action button-reject" data-review-application="${item.id}" data-status="rejected">Reject</button></div></td></tr>`).join('') : '<tr><td colspan="4" class="empty-state">No applications awaiting review.</td></tr>';
    const renewalRows = document.querySelector('[data-admin-renewal-rows]');
    renewalRows.innerHTML = renewals.renewals.length ? renewals.renewals.map(item => `<tr><td><strong>${escapeHTML(item.first_name)} ${escapeHTML(item.last_name)}</strong><br><span class="muted">${escapeHTML(item.student_id)}</span></td><td>${escapeHTML(item.academic_year)}</td><td>${escapeHTML(dateText(item.submitted_at.slice(0, 10)))}</td><td><div class="action-group"><button class="button-action button-approve" data-review-renewal="${item.id}" data-status="approved">Approve</button><button class="button-action button-reject" data-review-renewal="${item.id}" data-status="rejected">Reject</button></div></td></tr>`).join('') : '<tr><td colspan="4" class="empty-state">No renewals awaiting review.</td></tr>';
    document.querySelector('[data-department-list]').innerHTML = departments.departments.map(item => `<li><span>${escapeHTML(item.name)}</span><button class="button-action button-reject" data-delete-department="${item.id}">Remove</button></li>`).join('') || '<li class="empty-state">No departments yet.</li>';
    document.querySelector('[data-year-list]').innerHTML = years.academic_years.map(item => `<li><span>${escapeHTML(item.name)}${Number(item.is_active) ? ' · Active' : ''}</span><button class="button-action button-edit" data-set-active-year="${item.id}">Set active</button><button class="button-action button-reject" data-delete-year="${item.id}">Remove</button></li>`).join('') || '<li class="empty-state">No academic years yet.</li>';
  } catch (error) {
    showMessage(document.querySelector('.page-message'), error.message, 'error');
  }
}

async function loadStudents(query = '') {
  try {
    const { students } = await api('admin/students', { query: { q: query } });
    const rows = document.querySelector('[data-student-rows]');
    rows.innerHTML = students.length ? students.map(item => `<tr><td><strong>${escapeHTML(item.first_name)} ${escapeHTML(item.last_name)}</strong><br><span class="muted">${escapeHTML(item.email)}</span></td><td>${escapeHTML(item.student_id || 'Not assigned')}</td><td>${escapeHTML(item.department)}</td><td>${statusPill(item.status)}</td><td><button class="button-action button-edit" data-edit-student="${item.id}">Edit</button></td></tr>`).join('') : '<tr><td colspan="5" class="empty-state">No student records match your search.</td></tr>';
  } catch (error) {
    showMessage(document.querySelector('.page-message'), error.message, 'error');
  }
}

document.addEventListener('click', async event => {
  const target = event.target.closest('button');
  if (!target) return;
  if (target.dataset.reviewApplication) await adminAction('admin/application-review', target.dataset.reviewApplication, target.dataset.status);
  if (target.dataset.reviewRenewal) await adminAction('admin/renewal-review', target.dataset.reviewRenewal, target.dataset.status);
  if (target.dataset.deleteDepartment || target.dataset.deleteYear) {
    const isDepartment = Boolean(target.dataset.deleteDepartment);
    try {
      await api(isDepartment ? 'admin/department-delete' : 'admin/academic-year-delete', { method: 'POST', body: JSON.stringify({ id: target.dataset.deleteDepartment || target.dataset.deleteYear }) });
      await refreshAdmin();
      showMessage(document.querySelector('.page-message'), 'Item removed.');
    } catch (error) {
      showMessage(document.querySelector('.page-message'), error.message, 'error');
    }
  }
  if (target.dataset.setActiveYear) {
    try {
      await api('admin/academic-year-active', { method: 'POST', body: JSON.stringify({ id: target.dataset.setActiveYear }) });
      await refreshAdmin();
      showMessage(document.querySelector('.page-message'), 'Active academic year updated.');
    } catch (error) {
      showMessage(document.querySelector('.page-message'), error.message, 'error');
    }
  }
  if (target.dataset.editStudent) openStudentEditor(target.dataset.editStudent);
});

async function openStudentEditor(id) {
  try {
    const { student, departments } = await api('admin/student', { query: { id } });
    const form = document.querySelector('[data-form="student-edit"]');
    Object.entries(student).forEach(([key, value]) => {
      if (form.elements[key]) form.elements[key].value = value ?? '';
    });
    const select = form.elements.department_id;
    select.replaceChildren(...departments.map(dept => new Option(dept.name, dept.id)));
    select.value = student.department_id;
    document.querySelector('[data-edit-dialog]').showModal();
  } catch (error) {
    showMessage(document.querySelector('.page-message'), error.message, 'error');
  }
}

document.querySelectorAll('[data-year]').forEach(element => element.textContent = new Date().getFullYear());
loadOptions();

if (document.body.dataset.page === 'student-dashboard') {
  requireRole('student').then(allowed => allowed && loadStudentDashboard().catch(error => showMessage(document.querySelector('.page-message'), error.message, 'error')));
}
if (document.body.dataset.page === 'admin-dashboard') {
  requireRole('admin').then(allowed => allowed && refreshAdmin());
}
if (document.body.dataset.page === 'students-management') {
  requireRole('admin').then(allowed => allowed && loadStudents());
}

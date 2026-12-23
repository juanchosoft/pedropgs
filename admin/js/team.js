$(function () { WA.init(); });

var WA = {
  boot: null,
  esc: function (v) { return $('<div>').text(v === null || v === undefined ? '' : String(v)).html(); },

  call: function (op, data) {
    return $.ajax({
      url: 'admin/ajax/team_ajax.php', type: 'POST', dataType: 'json',
      data: $.extend({ op: op }, data || {}),
      headers: { 'X-CSRF-Token': $('meta[name="csrf-token"]').attr('content') }
    });
  },
  fail: function (xhr) {
    var b = xhr && xhr.responseJSON;
    var msg = (b && b.error) || 'Something went wrong. Please try again.';
    if (b && b.fields) { var k = Object.keys(b.fields)[0]; if (k && b.fields[k] && typeof b.fields[k] === 'string') { msg = b.fields[k]; } }
    swal('Error', msg, 'error');
  },
  ok: function (title) { swal({ title: title, type: 'success', timer: 1400, showConfirmButton: false }); },
  pill: function (s) { return '<span class="pill ' + WA.esc(s) + '">' + WA.esc(String(s).replace('_', ' ')) + '</span>'; },
  opts: function (list, valKey, labelKey, blank) {
    var h = blank ? '<option value="">' + WA.esc(blank) + '</option>' : '';
    $.each(list, function (_, i) { h += '<option value="' + WA.esc(i[valKey]) + '">' + WA.esc(i[labelKey]) + '</option>'; });
    return h;
  },
  local: function (utc) {
    if (!utc) { return ''; }
    var d = new Date(utc.replace(' ', 'T') + 'Z');
    return isNaN(d) ? utc : d.toLocaleString();
  },

  init: function () {
    $('#btnRefresh').on('click', function () { WA.loadAll(); });
    WA.call('bootstrap').done(function (r) {
      WA.boot = r.data;
      var b = WA.boot;
      $('select[name=employee_id]').html(WA.opts(b.employees, 'id', 'name'));
      if (!b.manager) { $('.waEmpWrap').hide(); }
      $('#leaveType').html(WA.opts(b.leave_types.map(function (t) { return { v: t, l: t }; }), 'v', 'l'));
      $('#matUnit').html(WA.opts(b.units, 'id', 'nombre', 'Select a property'));
      $('#annUnit').html(WA.opts(b.units, 'id', 'nombre', 'All properties'));
      $('#ntcUnit').html(WA.opts(b.units, 'id', 'nombre', 'Select a property'));
      $('#welcomeEmp').html(WA.opts(b.employees, 'id', 'name'));
      $('#annIssuer, #ntcIssuer').val(b.user_name);
      var warn = [];
      if (!b.notifications_enabled) { warn.push('Phone notifications are turned off: requests are saved but nobody is notified.'); }
      if (b.manager && b.owners === 0) { warn.push('There are no supervisors to notify yet. Add one in Voice Settings > Responders, mark "Is the owner" and add a phone.'); }
      if (!b.me) { warn.push('Your user is not linked to an employee, so you cannot create requests for yourself.'); }
      if (warn.length) { $('#waBanner').html(WA.esc(warn.join(' '))).show(); }
      WA.bind();
      WA.loadAll();
      var tab = (location.hash || '').replace('#', '');
      if (tab && $('#tab' + tab).length) { $('#waTabs a[href="#tab' + tab + '"]').tab('show'); }
    }).fail(WA.fail);
  },

  bind: function () {
    WA.form('#fLeave', 'leave_create', 'Request sent', function () { WA.loadLeave(); });
    WA.form('#fMat', 'mat_create', 'Request sent', function () { WA.loadMat(); });
    WA.form('#fAnn', 'ann_send', null, function (d) { WA.ok('Sent to ' + d.recipients + ' employee(s)'); WA.loadAnn(); });
    WA.form('#fNtc', 'ntc_send', null, function (d) { WA.ok('Sent to ' + d.recipients + ' contact(s)'); WA.loadNtc(); });
    $('#fWelcome').on('submit', function (e) {
      e.preventDefault();
      WA.call('welcome_send', { employee_id: $('#welcomeEmp').val() }).done(function (r) {
        if (r.data.sent) { WA.ok('Welcome message queued'); } else { swal('Not sent', 'That employee has no valid phone, was already welcomed, or notifications are turned off.', 'info'); }
      }).fail(WA.fail);
    });
    $('#btnMatReport').on('click', function () {
      WA.call('mat_report', {}).done(function (r) {
        var d = r.data;
        swal('Report', d.requests + ' request(s) for today. Sent to ' + d.sent + ' supervisor(s).', 'success');
      }).fail(WA.fail);
    });
    $('#tLeave').on('click', '[data-leave]', function () {
      var code = $(this).data('code'), approve = $(this).data('leave') === 'approve';
      WA.call('leave_decide', { code: code, decision: approve ? 'approve' : 'decline' }).done(function () { WA.ok(approve ? 'Approved' : 'Declined'); WA.loadLeave(); }).fail(WA.fail);
    });
    $('#tMat').on('click', '[data-mat]', function () {
      var code = $(this).data('code'), act = $(this).data('mat');
      if (act === 'approve') {
        WA.call('mat_approve', { code: code }).done(function () { WA.ok('Approved'); WA.loadMat(); }).fail(WA.fail);
      } else if (act === 'decline') {
        WA.modal('Decline ' + code, '<label class="lbl">Reason for declining</label><textarea class="form-control" id="mReason" rows="3" maxlength="500"></textarea>', function () {
          return WA.call('mat_decline', { code: code, reason: $('#mReason').val() });
        }, 'Declined', WA.loadMat);
      } else if (act === 'ready') {
        WA.modal('Items ready: ' + code,
          '<label class="lbl">Pickup or delivery location</label><input class="form-control mb-2" id="mLoc" maxlength="190" placeholder="Main Maintenance Warehouse">' +
          '<label class="lbl">Available date and time</label><input class="form-control mb-2" id="mAt" maxlength="120" placeholder="December 10, 2026 - 7:00 AM">' +
          '<label class="lbl">Person in charge</label><input class="form-control" id="mPerson" maxlength="120" value="' + WA.esc(WA.boot.user_name) + '">',
          function () { return WA.call('mat_ready', { code: code, pickup_location: $('#mLoc').val(), available_at: $('#mAt').val(), person_in_charge: $('#mPerson').val() }); },
          'The employee was notified', WA.loadMat);
      }
    });
  },

  form: function (sel, op, okMsg, done) {
    $(sel).on('submit', function (e) {
      e.preventDefault();
      var $f = $(this), $b = $f.find('button[type=submit]').prop('disabled', true);
      WA.call(op, $f.serialize ? $f.serializeArray().reduce(function (o, i) { o[i.name] = i.value; return o; }, {}) : {})
        .done(function (r) { if (okMsg) { WA.ok(okMsg); } $f[0].reset(); if (WA.boot) { $('#annIssuer,#ntcIssuer').val(WA.boot.user_name); } done(r.data); })
        .fail(WA.fail).always(function () { $b.prop('disabled', false); });
    });
  },

  modal: function (title, bodyHtml, action, okMsg, reload) {
    $('#waModalTitle').text(title);
    $('#waModalBody').html(bodyHtml);
    $('#waModalOk').off('click').on('click', function () {
      var $b = $(this).prop('disabled', true);
      action().done(function () { $('#waModal').modal('hide'); WA.ok(okMsg); reload(); }).fail(WA.fail).always(function () { $b.prop('disabled', false); });
    });
    $('#waModal').modal('show');
  },

  loadAll: function () { WA.loadLeave(); WA.loadMat(); if (WA.boot && WA.boot.manager) { WA.loadAnn(); WA.loadNtc(); WA.loadLog(); } },

  loadLeave: function () {
    WA.call('leave_list').done(function (r) {
      var h = '';
      $.each(r.data, function (_, l) {
        var act = (WA.boot.manager && l.status === 'pending')
          ? '<button class="btn btn-sm btn-dark" data-leave="approve" data-code="' + WA.esc(l.code) + '">Approve</button> <button class="btn btn-sm btn-outline-danger" data-leave="decline" data-code="' + WA.esc(l.code) + '">Decline</button>'
          : (l.decided_by ? '<span class="muted">' + WA.esc(l.decided_by) + ' (' + WA.esc(l.decided_via) + ')</span>' : '');
        h += '<tr><td><b>' + WA.esc(l.code) + '</b></td><td>' + WA.esc(l.employee_name) + '</td><td>' + WA.esc(l.leave_type) + '</td><td>' + WA.esc(l.start_date) + ' &rarr; ' + WA.esc(l.end_date) + '</td><td>' + WA.esc(l.days) + '</td><td class="cell-wrap">' + WA.esc(l.reason) + '</td><td>' + WA.pill(l.status) + '</td><td>' + act + '</td></tr>';
      });
      $('#tLeave tbody').html(h || '<tr><td colspan="8" class="muted">No time off requests yet.</td></tr>');
    }).fail(WA.fail);
  },

  loadMat: function () {
    WA.call('mat_list').done(function (r) {
      var h = '';
      $.each(r.data, function (_, m) {
        var act = '';
        if (WA.boot.manager) {
          if (m.status === 'pending') { act = '<button class="btn btn-sm btn-dark" data-mat="approve" data-code="' + WA.esc(m.code) + '">Approve</button> <button class="btn btn-sm btn-outline-danger" data-mat="decline" data-code="' + WA.esc(m.code) + '">Decline</button>'; }
          if (m.status === 'approved' || m.status === 'missing') { act = '<button class="btn btn-sm btn-dark" data-mat="ready" data-code="' + WA.esc(m.code) + '">Mark ready</button>'; }
        }
        var extra = m.status === 'declined' && m.decline_reason ? '<div class="muted">' + WA.esc(m.decline_reason) + '</div>' : (m.status === 'ready' ? '<div class="muted">' + WA.esc(m.ready_location) + ' &middot; ' + WA.esc(m.ready_at_text) + '</div>' : '');
        h += '<tr><td><b>' + WA.esc(m.code) + '</b>' + (parseInt(m.review_requested, 10) ? ' <span class="pill needs_info">review asked</span>' : '') + '</td><td>' + WA.esc(m.employee_name) + '</td><td>' + WA.esc(m.property) + '<div class="muted">' + WA.esc(m.work_location) + '</div></td><td>' + WA.esc(m.work_date) + '</td><td class="cell-wrap">' + WA.esc(m.items) + '</td><td>' + WA.pill(m.status) + extra + '</td><td>' + act + '</td></tr>';
      });
      $('#tMat tbody').html(h || '<tr><td colspan="7" class="muted">No requests yet.</td></tr>');
    }).fail(WA.fail);
  },

  loadAnn: function () {
    WA.call('ann_list').done(function (r) {
      var h = '';
      $.each(r.data, function (_, a) { h += '<tr><td><b>' + WA.esc(a.code) + '</b></td><td class="cell-wrap">' + WA.esc(a.subject) + '</td><td>' + WA.esc(a.effective_date) + '</td><td>' + WA.esc(a.total) + '</td><td>' + WA.esc(a.acknowledged || 0) + '</td><td>' + WA.esc(a.needs_info || 0) + '</td></tr>'; });
      $('#tAnn tbody').html(h || '<tr><td colspan="6" class="muted">No announcements yet.</td></tr>');
    }).fail(WA.fail);
  },

  loadNtc: function () {
    WA.call('ntc_list').done(function (r) {
      var h = '';
      $.each(r.data, function (_, a) { h += '<tr><td><b>' + WA.esc(a.code) + '</b></td><td>' + WA.esc(a.unit_name) + '</td><td class="cell-wrap">' + WA.esc(a.subject) + '</td><td>' + WA.esc(a.effective_date) + '</td><td>' + WA.esc(a.total) + '</td><td>' + WA.esc(a.acknowledged || 0) + '</td><td>' + WA.esc(a.needs_info || 0) + '</td></tr>'; });
      $('#tNtc tbody').html(h || '<tr><td colspan="7" class="muted">No notices yet.</td></tr>');
    }).fail(WA.fail);
  },

  loadLog: function () {
    WA.call('log_list').done(function (r) {
      var h = '';
      $.each(r.data.messages, function (_, m) {
        var st = m.read_at ? 'read' : (m.delivered_at ? 'delivered' : m.status);
        h += '<tr><td>' + WA.esc(WA.local(m.created_at)) + '</td><td>' + WA.esc(m.recipient) + '</td><td>' + WA.esc(m.template) + '</td><td>' + WA.pill(st) + '</td><td>' + WA.esc(WA.local(m.delivered_at)) + '</td><td>' + WA.esc(WA.local(m.read_at)) + '</td><td class="muted">' + WA.esc(m.last_error) + '</td></tr>';
      });
      $('#tLog tbody').html(h || '<tr><td colspan="7" class="muted">Nothing sent yet.</td></tr>');
      var p = '';
      $.each(r.data.replies, function (_, a) { p += '<tr><td>' + WA.esc(WA.local(a.created_at)) + '</td><td>' + WA.esc(a.from_e164) + '</td><td>' + WA.esc(a.action) + '</td><td>' + WA.esc(a.ref) + '</td><td>' + WA.pill(a.status) + ' <span class="muted">' + WA.esc(a.result) + '</span></td></tr>'; });
      $('#tReplies tbody').html(p || '<tr><td colspan="5" class="muted">No replies yet.</td></tr>');
    }).fail(WA.fail);
  }
};

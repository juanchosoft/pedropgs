<?php
require './admin/include/generic_classes.php';
require_once './admin/bootstrap_pgs.php';
$tipo = SessionData::getUserType();
$isManager = SessionData::superAdministrador() || $tipo === 'Administrador';
$modulo = 'WhatsApp Center';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include './admin/include/generic_head.php'; ?>
  <meta name="csrf-token" content="<?php echo htmlspecialchars(\Pgs\Core\Csrf::token()); ?>">
  <title>WhatsApp Center</title>
  <style>
    .pgs-ui{ --brand:#E10600; --ink:#0B0F19; --muted:#64748b; --bg:#F6F7FB; --card:#fff; --border:#e7eaf1; }
    .pgs-ui .page-wrap{ padding: 6px 0 18px; }
    .pgs-ui .hero{ border-radius:24px; padding:18px 20px; margin-bottom:16px; background:linear-gradient(135deg,#0B0F19 0%,#1a1f2e 60%,#E10600 160%); color:#fff; box-shadow:0 18px 60px rgba(2,6,23,.12); }
    .pgs-ui .hero h3{ margin:0; font-weight:1000; color:#fff; }
    .pgs-ui .hero p{ margin:6px 0 0; opacity:.85; }
    .pgs-ui .card{ border:1px solid var(--border); border-radius:18px; box-shadow:0 10px 26px rgba(2,6,23,.06); }
    .pgs-ui .nav-tabs .nav-link{ font-weight:800; color:var(--ink); }
    .pgs-ui .nav-tabs .nav-link.active{ color:var(--brand); border-bottom:3px solid var(--brand); }
    .pgs-ui .pill{ display:inline-block; padding:3px 10px; border-radius:999px; font-size:12px; font-weight:800; background:#F6F7FB; color:#0B0F19; }
    .pgs-ui .pill.pending{ background:#E10600; color:#fff; }
    .pgs-ui .pill.approved,.pgs-ui .pill.ready,.pgs-ui .pill.acknowledged,.pgs-ui .pill.read{ background:#0B0F19; color:#fff; }
    .pgs-ui .pill.declined,.pgs-ui .pill.missing,.pgs-ui .pill.failed,.pgs-ui .pill.needs_info{ background:rgba(225,6,0,.1); color:#B30500; }
    .pgs-ui .pill.received,.pgs-ui .pill.delivered,.pgs-ui .pill.sent{ background:#e7eaf1; color:#0B0F19; }
    .pgs-ui .muted{ color:var(--muted); }
    .pgs-ui .cell-wrap{ max-width:340px; word-break:break-word; }
    .pgs-ui label.lbl{ color:var(--muted); font-size:12px; font-weight:800; text-transform:uppercase; letter-spacing:.04em; margin:0 0 3px; }
    .pgs-ui .banner{ border-radius:12px; padding:10px 14px; margin-bottom:12px; font-weight:700; background:rgba(225,6,0,.08); color:#B30500; border:1px solid rgba(225,6,0,.3); }
  </style>
</head>
<body>
<div id="main-wrapper">
  <?php include './admin/include/generic_header.php'; ?>
  <div class="deznav"><div class="deznav-scroll"><?php include './admin/include/generic_navbar.php'; ?></div></div>

  <div class="content-body">
    <div class="container-fluid">
      <div class="pgs-ui">
        <div class="page-wrap">
          <div class="page-titles">
            <ol class="breadcrumb">
              <li class="breadcrumb-item"><a href="javascript:void(0)">Home</a></li>
              <li class="breadcrumb-item active"><a href="javascript:void(0)">WhatsApp Center</a></li>
            </ol>
          </div>

          <div class="hero d-flex justify-content-between align-items-center flex-wrap">
            <div>
              <h3>WhatsApp Center</h3>
              <p>Leave, tools and materials, announcements and customer notices. Supervisors answer from WhatsApp with one tap.</p>
            </div>
            <button type="button" class="btn btn-light" id="btnRefresh" style="font-weight:900;"><i class="fa fa-refresh"></i> Refresh</button>
          </div>

          <div id="waBanner" class="banner" style="display:none;"></div>

          <ul class="nav nav-tabs mb-3" id="waTabs">
            <li class="nav-item"><a class="nav-link active" data-toggle="tab" href="#tabLeave">Leave</a></li>
            <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tabMat">Tools &amp; Materials</a></li>
            <?php if ($isManager): ?>
            <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tabAnn">Announcements</a></li>
            <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tabNtc">Customer notices</a></li>
            <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tabLog">Messages</a></li>
            <?php endif; ?>
          </ul>

          <div class="tab-content">
            <!-- LEAVE -->
            <div class="tab-pane fade show active" id="tabLeave">
              <div class="card mb-3"><div class="card-body">
                <h5 class="mb-3">New leave request</h5>
                <form id="fLeave" class="form-row">
                  <div class="form-group col-md-3 waEmpWrap"><label class="lbl">Employee</label><select class="form-control" name="employee_id"></select></div>
                  <div class="form-group col-md-3"><label class="lbl">Leave type</label><select class="form-control" name="leave_type" id="leaveType"></select></div>
                  <div class="form-group col-md-2"><label class="lbl">Start date</label><input type="date" class="form-control" name="start_date" required></div>
                  <div class="form-group col-md-2"><label class="lbl">End date</label><input type="date" class="form-control" name="end_date" required></div>
                  <div class="form-group col-md-12"><label class="lbl">Reason</label><input type="text" class="form-control" name="reason" maxlength="500" required></div>
                  <div class="col-12"><button class="btn btn-danger" type="submit" style="font-weight:900;">Send request</button>
                  <span class="muted ml-2">Supervisors get it on WhatsApp and can approve or decline it there.</span></div>
                </form>
              </div></div>
              <div class="card"><div class="card-body table-responsive">
                <table class="table table-hover" id="tLeave"><thead><tr><th>Code</th><th>Employee</th><th>Type</th><th>Dates</th><th>Days</th><th>Reason</th><th>Status</th><th></th></tr></thead><tbody></tbody></table>
              </div></div>
            </div>

            <!-- MATERIALS -->
            <div class="tab-pane fade" id="tabMat">
              <div class="card mb-3"><div class="card-body">
                <h5 class="mb-3">New tools and materials request</h5>
                <form id="fMat" class="form-row">
                  <div class="form-group col-md-3 waEmpWrap"><label class="lbl">Employee</label><select class="form-control" name="employee_id"></select></div>
                  <div class="form-group col-md-3"><label class="lbl">Property</label><select class="form-control" name="unidad_id" id="matUnit"></select></div>
                  <div class="form-group col-md-3"><label class="lbl">Work location</label><input type="text" class="form-control" name="work_location" maxlength="190" placeholder="Building 3, Unit 205" required></div>
                  <div class="form-group col-md-3"><label class="lbl">Scheduled work date</label><input type="date" class="form-control" name="work_date" required></div>
                  <div class="form-group col-md-12"><label class="lbl">Work description</label><input type="text" class="form-control" name="work_description" maxlength="600" required></div>
                  <div class="form-group col-md-12"><label class="lbl">Tools and materials</label><textarea class="form-control" name="items" rows="3" maxlength="2000" placeholder="10 PVC pipes, 6 elbows, 1 pipe wrench" required></textarea></div>
                  <div class="col-12"><button class="btn btn-danger" type="submit" style="font-weight:900;">Send request</button>
                  <?php if ($isManager): ?><button class="btn btn-outline-dark ml-2" type="button" id="btnMatReport">Send today's report to supervisors</button><?php endif; ?></div>
                </form>
              </div></div>
              <div class="card"><div class="card-body table-responsive">
                <table class="table table-hover" id="tMat"><thead><tr><th>Code</th><th>Employee</th><th>Property</th><th>Work date</th><th>Items</th><th>Status</th><th></th></tr></thead><tbody></tbody></table>
              </div></div>
            </div>

            <?php if ($isManager): ?>
            <!-- ANNOUNCEMENTS -->
            <div class="tab-pane fade" id="tabAnn">
              <div class="card mb-3"><div class="card-body">
                <h5 class="mb-3">New employee announcement</h5>
                <form id="fAnn" class="form-row">
                  <div class="form-group col-md-4"><label class="lbl">Subject</label><input type="text" class="form-control" name="subject" maxlength="190" required></div>
                  <div class="form-group col-md-3"><label class="lbl">Effective date</label><input type="date" class="form-control" name="effective_date" required></div>
                  <div class="form-group col-md-3"><label class="lbl">Issued by</label><input type="text" class="form-control" name="issued_by" maxlength="120" id="annIssuer"></div>
                  <div class="form-group col-md-2"><label class="lbl">Property (optional)</label><select class="form-control" name="unidad_id" id="annUnit"></select></div>
                  <div class="form-group col-md-12"><label class="lbl">Details</label><textarea class="form-control" name="details" rows="3" maxlength="1000" required></textarea></div>
                  <div class="col-12"><button class="btn btn-danger" type="submit" style="font-weight:900;">Send to employees</button>
                  <span class="muted ml-2">Goes to every active employee with a phone (or only to those of the selected property).</span></div>
                </form>
                <hr>
                <form id="fWelcome" class="form-inline">
                  <label class="lbl mr-2">Send welcome message to</label>
                  <select class="form-control mr-2" name="employee_id" id="welcomeEmp"></select>
                  <button class="btn btn-outline-dark" type="submit">Send welcome</button>
                </form>
              </div></div>
              <div class="card"><div class="card-body table-responsive">
                <table class="table table-hover" id="tAnn"><thead><tr><th>Code</th><th>Subject</th><th>Effective</th><th>Sent</th><th>Acknowledged</th><th>Need info</th></tr></thead><tbody></tbody></table>
              </div></div>
            </div>

            <!-- CUSTOMER NOTICES -->
            <div class="tab-pane fade" id="tabNtc">
              <div class="card mb-3"><div class="card-body">
                <h5 class="mb-3">New customer notice</h5>
                <form id="fNtc" class="form-row">
                  <div class="form-group col-md-4"><label class="lbl">Property (community)</label><select class="form-control" name="unidad_id" id="ntcUnit" required></select></div>
                  <div class="form-group col-md-4"><label class="lbl">Subject</label><input type="text" class="form-control" name="subject" maxlength="190" required></div>
                  <div class="form-group col-md-2"><label class="lbl">Effective date</label><input type="date" class="form-control" name="effective_date" required></div>
                  <div class="form-group col-md-2"><label class="lbl">Issued by</label><input type="text" class="form-control" name="issued_by" maxlength="120" id="ntcIssuer"></div>
                  <div class="form-group col-md-12"><label class="lbl">Notice details</label><textarea class="form-control" name="details" rows="3" maxlength="1000" required></textarea></div>
                  <div class="col-12"><button class="btn btn-danger" type="submit" style="font-weight:900;">Send to the property's contacts</button>
                  <span class="muted ml-2">Uses the phones saved for that property in Voice Settings &gt; Property phones.</span></div>
                </form>
              </div></div>
              <div class="card"><div class="card-body table-responsive">
                <table class="table table-hover" id="tNtc"><thead><tr><th>Code</th><th>Property</th><th>Subject</th><th>Effective</th><th>Sent</th><th>Acknowledged</th><th>Need assistance</th></tr></thead><tbody></tbody></table>
              </div></div>
            </div>

            <!-- MESSAGES -->
            <div class="tab-pane fade" id="tabLog">
              <div class="card mb-3"><div class="card-body table-responsive">
                <h5>WhatsApp messages sent</h5>
                <table class="table table-sm" id="tLog"><thead><tr><th>When</th><th>To</th><th>Template</th><th>Status</th><th>Delivered</th><th>Read</th><th>Error</th></tr></thead><tbody></tbody></table>
              </div></div>
              <div class="card"><div class="card-body table-responsive">
                <h5>Button replies received</h5>
                <table class="table table-sm" id="tReplies"><thead><tr><th>When</th><th>From</th><th>Action</th><th>Reference</th><th>Result</th></tr></thead><tbody></tbody></table>
              </div></div>
            </div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="waModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" role="document"><div class="modal-content">
    <div class="modal-header"><h5 class="modal-title" id="waModalTitle"></h5><button type="button" class="close" data-dismiss="modal"><span>&times;</span></button></div>
    <div class="modal-body" id="waModalBody"></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-dark" data-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" id="waModalOk" style="font-weight:900;">Confirm</button></div>
  </div></div>
</div>

<?php include './admin/include/gerenic_footer.php'; ?>
<?php include './admin/include/gerenic_script.php'; ?>
<script src="./admin/js/whatsapp_center.js"></script>
</body>
</html>

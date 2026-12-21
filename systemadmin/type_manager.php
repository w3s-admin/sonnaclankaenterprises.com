<?
require_once '../cpad/clsCommonBase.php';
require_once '../cpad/clsLookup.php';
CommonBase::IsAdminUser();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CommonBase::requireValidCsrf();
}

$table = 'type';
$errmsg = '';
$msg = '';

// The vehicle forms recognise motorcycles by this exact type name (it switches
// Make and Body Type to the motorcycle options), so it must not be renamed.
$motorcycleType = 'Motor Bicycle';

$dbh = (new ControlPadDB())->dbh;

if (isset($_POST['lookup_add_btn'])) {
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($name === '') {
        $errmsg = 'Name is required.';
    } elseif (strlen($name) > 200) {
        $errmsg = 'That name is too long.';
    } else {
        $stmt = $dbh->prepare("SELECT Id, status FROM `type` WHERE name = ? ORDER BY (status = 1) DESC LIMIT 1");
        $stmt->execute(array($name));
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            Lookup::add($table, array('name' => $name, 'status' => 1));
            $msg = 'Vehicle type added.';
        } elseif ($existing['status'] == 1) {
            $errmsg = 'That vehicle type already exists.';
        } else {
            // Deleted types are only hidden, so bring the old one back.
            Lookup::update($table, $existing['Id'], array('name' => $name, 'status' => 1));
            $msg = 'Vehicle type restored.';
        }
    }
}

if (isset($_POST['lookup_update_btn'])) {
    $id = CommonBase::decrypt($_POST['edit_id'] ?? '');
    $name = trim((string) ($_POST['name'] ?? ''));
    $current = is_numeric($id) ? Lookup::getById($table, $id) : false;
    if (!$current) {
        $errmsg = 'That vehicle type could not be found.';
    } elseif ($name === '') {
        $errmsg = 'Name is required.';
    } elseif (strlen($name) > 200) {
        $errmsg = 'That name is too long.';
    } elseif ($current['name'] === $motorcycleType && $name !== $motorcycleType) {
        $errmsg = '"' . $motorcycleType . '" cannot be renamed, because the vehicle forms use it to show motorcycle makes and body types.';
    } elseif (Lookup::nameExists($table, $name, $id)) {
        $errmsg = 'Another vehicle type (possibly a deleted one) already has that name.';
    } else {
        Lookup::update($table, $id, array('name' => $name));
        $msg = 'Vehicle type updated.';
    }
}

if (isset($_POST['lookup_delete_btn'])) {
    $id = CommonBase::decrypt($_POST['del_id'] ?? '');
    if (is_numeric($id)) {
        // A vehicle whose type is missing from the list would silently switch to
        // another type the next time it is edited.
        $stmt = $dbh->prepare("SELECT COUNT(*) FROM advert WHERE fk_type = ? AND (status IS NULL OR status <> 0)");
        $stmt->execute(array($id));
        $inUse = (int) $stmt->fetchColumn();
        if ($inUse > 0) {
            $errmsg = 'This type is used by ' . $inUse . ($inUse === 1 ? ' vehicle' : ' vehicles') . '. Change the type on those vehicles first.';
        } else {
            Lookup::softDelete($table, $id);
            $msg = 'Vehicle type deleted.';
        }
    }
}

$editRow = null;
if (isset($_GET['edit'])) {
    $editId = CommonBase::decrypt($_GET['edit']);
    if (is_numeric($editId)) {
        $editRow = Lookup::getById($table, $editId);
    }
}

$rows = $dbh->query("SELECT t.Id, t.name, COUNT(a.Id) AS vehicles FROM `type` t "
        . "LEFT JOIN advert a ON a.fk_type = t.Id AND (a.status IS NULL OR a.status <> 0) "
        . "WHERE t.status = 1 GROUP BY t.Id, t.name ORDER BY t.name ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
    <head>
        <? include_once './inc/comman_head_admin.php'; ?>
    </head>
    <body>
        <div id="qLoverlay"></div>
        <div id="qLbar"></div>

        <? include_once './inc/pagehead.php'; ?>

        <div id="wrapper">
            <div class="resBtn"><a href="#"><span class="icon16 minia-icon-list-3"></span></a></div>

            <? include_once './inc/slideBar.php'; ?>

            <div id="content" class="clearfix">
                <div class="contentwrapper">

                    <div class="heading">
                        <h3>Vehicle Type Manager</h3>
                        <ul class="breadcrumb">
                            <li>You are here:</li>
                            <li>Vehicle Attributes</li>
                            <li class="active">Vehicle Type Manager</li>
                        </ul>
                    </div>

                    <div class="row-fluid">
                        <div class="span4">
                            <div class="admin-card">
                                <h4 style="margin-top:0;"><?= $editRow ? 'Edit Vehicle Type' : 'Add New Vehicle Type' ?></h4>
                                <?php if ($errmsg): ?><div class="alert alert-error"><?= htmlspecialchars($errmsg) ?></div><?php endif; ?>
                                <?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
                                <form method="post">
                                    <?php if ($editRow): ?>
                                    <input type="hidden" name="edit_id" value="<?= CommonBase::encrypt($editRow['Id']) ?>">
                                    <?php endif; ?>
                                    <div class="control-group">
                                        <label class="form-label">Name</label>
                                        <input type="text" name="name" class="span12" maxlength="200" value="<?= htmlspecialchars($editRow['name'] ?? '') ?>" required>
                                    </div>
                                    <p><small>For motorcycles, use the name <strong><?= $motorcycleType ?></strong> exactly. It switches the vehicle form to motorcycle makes and body types.</small></p>
                                    <button type="submit" name="<?= $editRow ? 'lookup_update_btn' : 'lookup_add_btn' ?>" class="btn btn-admin-primary">
                                        <?= $editRow ? 'Update' : 'Add Vehicle Type' ?>
                                    </button>
                                    <?php if ($editRow): ?>
                                    <a href="type_manager.php" class="btn">Cancel</a>
                                    <?php endif; ?>
                                </form>
                            </div>
                        </div>
                        <div class="span8">
                            <div class="admin-card">
                                <table class="table table-striped dynamicTable_user">
                                    <thead>
                                        <tr><th>Name</th><th>Vehicles</th><th style="width:150px;">Actions</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($rows as $row): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($row['name'] ?? '') ?></td>
                                            <td><?= (int) $row['vehicles'] ?></td>
                                            <td>
                                                <a href="?edit=<?= CommonBase::encrypt($row['Id']) ?>" class="btn btn-small">Edit</a>
                                                <form method="post" action="type_manager.php" style="display:inline" onsubmit="return confirm('Delete this vehicle type?')">
                                                    <input type="hidden" name="del_id" value="<?= CommonBase::encrypt($row['Id']) ?>">
                                                    <button type="submit" name="lookup_delete_btn" class="btn btn-small btn-admin-danger">Delete</button>
                                                </form>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>

        <? include_once './inc/comman_js.php'; ?>
    </body>
</html>

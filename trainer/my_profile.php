<?php
// ============================================
// TRAINER - MY PROFILE
// View and manage personal account
// ============================================

require_once '../includes/session.php';
require_once '../includes/auth.php';
require_once '../includes/functions.php';
require_once '../includes/password_rules_ui.php';   // the requirements box under the new-password fields

$auth->requireRole(['trainer']);

$user_id = $_SESSION['user_id'];
$db = Database::getInstance();

// Get trainer details
$trainer = $db->query("
    SELECT t.*, u.first_name, u.last_name, u.email, u.contact_number, u.profile_photo,
           b.branch_name
    FROM trainers t
    JOIN users u ON t.user_id = u.user_id
    LEFT JOIN branches b ON t.branch_id = b.branch_id
    WHERE t.user_id = :uid
")->bind(':uid', $user_id)->single();

if (!$trainer) {
    echo '<div class="alert alert-danger">Trainer profile not found</div>';
    exit();
}

// Helper: build profile photo URL or return '' to show initials
function getProfilePhotoUrl($photo_path) {
    if (empty($photo_path)) return '';
    $full = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/' . $photo_path;
    if (file_exists($full)) {
        return BASE_PATH . '/' . $photo_path . '?v=' . filemtime($full);
    }
    return '';
}

$photoUrl = getProfilePhotoUrl($trainer['profile_photo'] ?? '');

// ============================================
// HANDLE PROFILE PHOTO UPLOAD
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_photo'])) {
    header('Content-Type: application/json');

    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'error' => 'Invalid or expired security token. Please refresh the page and try again.']);
        exit();
    }

    if (!isset($_FILES['profile_photo']) || $_FILES['profile_photo']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'error' => 'No file uploaded or upload error.']);
        exit();
    }

    $file    = $_FILES['profile_photo'];
    $allowed = ['image/jpeg', 'image/png', 'image/jpg'];
    $maxSize = 2 * 1024 * 1024; // 2 MB

    $finfo    = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!in_array($mimeType, $allowed)) {
        echo json_encode(['success' => false, 'error' => 'Only JPG and PNG files are allowed.']);
        exit();
    }
    if ($file['size'] > $maxSize) {
        echo json_encode(['success' => false, 'error' => 'File size must not exceed 2MB.']);
        exit();
    }

    // Path: JC/uploads/profile_photos/trainer/{user_id}.jpg
    $ext       = ($mimeType === 'image/png') ? 'png' : 'jpg';
    $uploadDir = $_SERVER['DOCUMENT_ROOT'] . BASE_PATH . '/uploads/profile_photos/trainer/';

    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    // Remove old file (any extension)
    foreach (['jpg', 'png'] as $oldExt) {
        $oldFile = $uploadDir . $user_id . '.' . $oldExt;
        if (file_exists($oldFile)) unlink($oldFile);
    }

    $filename   = $user_id . '.' . $ext;
    $targetPath = $uploadDir . $filename;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        echo json_encode(['success' => false, 'error' => 'Failed to save file. Check folder permissions.']);
        exit();
    }

    $dbPath = 'uploads/profile_photos/trainer/' . $filename;
    $db->query("UPDATE users SET profile_photo = :photo WHERE user_id = :uid")
        ->bind(':photo', $dbPath)
        ->bind(':uid', $user_id)
        ->execute();

    echo json_encode([
        'success'   => true,
        'message'   => 'Profile photo updated!',
        'photo_url' => BASE_PATH . '/' . $dbPath . '?v=' . time()
    ]);
    exit();
}

// Handle profile update
$message = $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['update_profile']) && !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid or expired security token. Please refresh the page and try again.';
    } elseif (isset($_POST['update_profile'])) {
        $first_name = sanitize($_POST['first_name']);
        $last_name = sanitize($_POST['last_name']);
        $contact_number = sanitize($_POST['contact_number']);
        $specialization = sanitize($_POST['specialization']);

        try {
            $db->beginTransaction();
            
            // Update user
            $db->query("UPDATE users SET first_name = :fn, last_name = :ln, contact_number = :cn WHERE user_id = :uid")
                ->bind(':fn', $first_name)
                ->bind(':ln', $last_name)
                ->bind(':cn', $contact_number)
                ->bind(':uid', $user_id)
                ->execute();
            
            // Update trainer
            $db->query("UPDATE trainers SET specialization = :spec WHERE trainer_id = :tid")
                ->bind(':spec', $specialization)
                ->bind(':tid', $trainer['trainer_id'])
                ->execute();
            
            $db->commit();
            $message = "Profile updated successfully!";
        } catch (Exception $e) {
            $db->rollback();
            $error = "Failed to update profile: " . $e->getMessage();
        }

        // Post-commit: re-fetch for display, deliberately outside the
        // try/catch above so a failure here can't call $db->rollback() on
        // an already-committed (or never-opened, on the error path) update.
        if (empty($error)) {
            try {
                $trainer = $db->query("
                    SELECT t.*, u.first_name, u.last_name, u.email, u.contact_number, u.profile_photo,
                           b.branch_name
                    FROM trainers t
                    JOIN users u ON t.user_id = u.user_id
                    LEFT JOIN branches b ON t.branch_id = b.branch_id
                    WHERE t.user_id = :uid
                ")->bind(':uid', $user_id)->single();

                $photoUrl = getProfilePhotoUrl($trainer['profile_photo'] ?? '');
            } catch (Exception $e) {
                error_log("Post-commit refresh failed after trainer profile update (user_id={$user_id}): " . $e->getMessage());
            }
        }
    }
}
?>

<!-- Page Title -->
<div class="page-title mb-4">
    <h2>
        <i class="fas fa-user-circle text-danger"></i>
        My Profile
    </h2>
    <p>Manage your personal information and trainer details</p>
</div>

<?php if($message): ?>
<div class="alert alert-success alert-dismissible fade show mb-4">
    <i class="fas fa-check-circle me-2"></i><?= $message ?>
    <button type="button" class="btn-close" onclick="this.closest('.alert').remove()"></button>
</div>
<?php endif; ?>

<?php if($error): ?>
<div class="alert alert-danger alert-dismissible fade show mb-4">
    <i class="fas fa-exclamation-circle me-2"></i><?= $error ?>
    <button type="button" class="btn-close" onclick="this.closest('.alert').remove()"></button>
</div>
<?php endif; ?>

<!-- Photo Upload Alert Container -->
<div id="photoAlertContainer"></div>

<!-- Profile Stats -->
<div class="stats-grid mb-4">
    <div class="stat-card">
        <div class="stat-label">Trainer Code</div>
        <div class="stat-value" style="font-size: 1.2rem;"><?= htmlspecialchars($trainer['trainer_code']) ?></div>
        <div class="stat-footer">Your unique identifier</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Branch</div>
        <div class="stat-value" style="font-size: 1.2rem;"><?= htmlspecialchars($trainer['branch_name'] ?? 'Not Assigned') ?></div>
        <div class="stat-footer">Assigned branch</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Experience</div>
        <div class="stat-value" style="font-size: 1.2rem;"><?= $trainer['years_experience'] ?? 0 ?> years</div>
        <div class="stat-footer">Since <?= date('Y', strtotime($trainer['hire_date'] ?? 'now')) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Status</div>
        <div class="stat-value" style="font-size: 1.2rem;">
            <span class="badge badge-success">Active</span>
        </div>
        <div class="stat-footer">Account status</div>
    </div>
</div>

<div class="row">
    <!-- Profile Form Card -->
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header">
                <div class="card-header-title">
                    <i class="fas fa-user-edit"></i>
                    Personal Information
                </div>
            </div>
            <div class="card-body">
                <form method="POST">
                    <?= csrf_field() ?>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-medium">First Name</label>
                            <input type="text" class="form-control" name="first_name" 
                                   value="<?= htmlspecialchars($trainer['first_name']) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-medium">Last Name</label>
                            <input type="text" class="form-control" name="last_name" 
                                   value="<?= htmlspecialchars($trainer['last_name']) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-medium">Email Address</label>
                            <input type="email" class="form-control" value="<?= htmlspecialchars($trainer['email']) ?>" disabled>
                            <small class="text-muted">Email cannot be changed. Contact administrator for changes.</small>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-medium">Contact Number</label>
                            <input type="text" class="form-control" name="contact_number" 
                                   value="<?= htmlspecialchars($trainer['contact_number'] ?? '') ?>" 
                                   placeholder="e.g., 09123456789">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-medium">Specialization</label>
                            <textarea class="form-control" name="specialization" rows="3" 
                                      placeholder="e.g., Weight Training, Cardio, Strength Conditioning, Yoga..."><?= htmlspecialchars($trainer['specialization'] ?? '') ?></textarea>
                        </div>
                    </div>
                    
                    <div class="d-flex justify-content-end mt-4">
                        <button type="submit" name="update_profile" class="btn btn-danger">
                            <i class="fas fa-save me-1"></i>Save Changes
                        </button>
                    </div>
                </form>
            </div>
        </div>
        
        <!-- Change Password Card -->
        <div class="card">
            <div class="card-header">
                <div class="card-header-title">
                    <i class="fas fa-key"></i>
                    Change Password
                </div>
            </div>
            <div class="card-body">
                <!-- STEP 1: Request Code -->
                <div id="pwStep1">
                    <p class="text-muted small">A one-time verification code will be sent to your email address.</p>
                    <button type="button" class="btn btn-outline-danger" onclick="requestPasswordCode()">
                        <i class="fas fa-envelope me-1"></i>Send Verification Code
                    </button>
                </div>

                <!-- STEP 2: Verify Code -->
                <div id="pwStep2" style="display:none;">
                    <div class="mb-3">
                        <label class="form-label fw-medium">Verification Code</label>
                        <input type="text" class="form-control" id="pw_code" maxlength="6" placeholder="6-digit code" style="letter-spacing:.25em; text-align:center;">
                        <div class="form-text">Code expires in 15 minutes.</div>
                    </div>
                    <button type="button" class="btn btn-outline-danger" onclick="verifyPasswordCode()">
                        <i class="fas fa-check-circle me-1"></i>Verify Code
                    </button>
                </div>

                <!-- STEP 3: Set New Password -->
                <div id="pwStep3" style="display:none;">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-medium" for="new_password">New Password</label>
                            <input type="password" class="form-control" id="new_password" autocomplete="new-password" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-medium" for="confirm_password">Confirm New Password</label>
                            <input type="password" class="form-control" id="confirm_password" autocomplete="new-password" required>
                        </div>
                    </div>
                    <?= jcPasswordRulesBox('new_password', 'confirm_password') ?>

                    <div class="d-flex justify-content-end mt-4">
                        <button type="button" class="btn btn-outline-danger" onclick="submitNewPassword()">
                            <i class="fas fa-lock me-1"></i>Change Password
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Right Sidebar -->
    <div class="col-lg-4">
        <!-- Profile Photo Card -->
        <div class="card mb-4">
            <div class="card-header">
                <div class="card-header-title">
                    <i class="fas fa-camera"></i>
                    Profile Photo
                </div>
            </div>
            <div class="card-body text-center" style="padding: 28px;">
                <!-- Photo preview circle -->
                <div id="photoPreviewWrap" style="width:120px;height:120px;border-radius:50%;overflow:hidden;border:3px solid var(--border, #e9ecef);margin:0 auto 14px;background:var(--surface-2, #f3f4f6);display:flex;align-items:center;justify-content:center;position:relative;">
                    <?php if ($photoUrl): ?>
                        <img id="photoPreview" src="<?= htmlspecialchars($photoUrl) ?>" alt="Profile" style="width:100%;height:100%;object-fit:cover;">
                    <?php else: ?>
                        <span id="photoPreviewInitials" style="font-size:2.5rem;font-weight:700;color:#dc3545;">
                            <?= strtoupper(substr($trainer['first_name'], 0, 1) . substr($trainer['last_name'], 0, 1)) ?>
                        </span>
                    <?php endif; ?>
                    <!-- Hover overlay -->
                    <label for="trainerPhotoInput" style="position:absolute;inset:0;border-radius:50%;background:rgba(0,0,0,0.35);display:flex;align-items:center;justify-content:center;cursor:pointer;opacity:0;transition:opacity .2s;"
                           onmouseover="this.style.opacity=1" onmouseout="this.style.opacity=0">
                        <i class="fas fa-camera" style="color:white;font-size:24px;"></i>
                    </label>
                </div>

                <p class="text-muted small mb-3">JPG or PNG · Max 2 MB</p>

                <!-- Hidden file input -->
                <input type="file" id="trainerPhotoInput" accept="image/jpeg,image/png" style="display:none;">

                <button type="button" class="btn btn-sm btn-danger" onclick="document.getElementById('trainerPhotoInput').click()">
                    <i class="fas fa-upload me-1"></i>Choose Photo
                </button>
                <button type="button" id="trainerSavePhotoBtn" class="btn btn-sm btn-outline-danger ms-1" style="display:none;" onclick="trainerUploadPhoto()">
                    <i class="fas fa-save me-1"></i>Save
                </button>
            </div>
        </div>
        
        <!-- Quick Stats Card -->
        <div class="card">
            <div class="card-header">
                <div class="card-header-title">
                    <i class="fas fa-chart-simple"></i>
                    Quick Stats
                </div>
            </div>
            <div class="card-body">
                <div class="d-flex justify-content-between mb-2">
                    <span>Active Members</span>
                    <span class="fw-bold"><?= $db->query("SELECT COUNT(*) as c FROM members WHERE primary_trainer_id = :tid")->bind(':tid', $trainer['trainer_id'])->single()['c'] ?? 0 ?></span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span>Today's Sessions</span>
                    <span class="fw-bold"><?= $db->query("SELECT COUNT(*) as c FROM sessions WHERE trainer_id = :tid AND session_date = CURDATE()")->bind(':tid', $trainer['trainer_id'])->single()['c'] ?? 0 ?></span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span>Completed Sessions (Month)</span>
                    <span class="fw-bold"><?= $db->query("SELECT COUNT(*) as c FROM sessions WHERE trainer_id = :tid AND status = 'Completed' AND MONTH(session_date)=MONTH(CURDATE())")->bind(':tid', $trainer['trainer_id'])->single()['c'] ?? 0 ?></span>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// ============================================
// TRAINER PROFILE PHOTO UPLOAD
// ============================================
var trainerPhotoInput = document.getElementById('trainerPhotoInput');
var trainerSavePhotoBtn = document.getElementById('trainerSavePhotoBtn');
var trainerSelectedFile = null;

if (trainerPhotoInput) {
    trainerPhotoInput.addEventListener('change', function () {
        const file = this.files[0];
        if (!file) return;

        const allowed = ['image/jpeg', 'image/png', 'image/jpg'];
        if (!allowed.includes(file.type)) {
            showPhotoAlert('Only JPG and PNG files are allowed.', 'danger');
            this.value = '';
            return;
        }
        if (file.size > 2 * 1024 * 1024) {
            showPhotoAlert('File must be 2MB or smaller.', 'danger');
            this.value = '';
            return;
        }

        trainerSelectedFile = file;

        const reader = new FileReader();
        reader.onload = function (e) {
            const wrap = document.getElementById('photoPreviewWrap');
            const initials = document.getElementById('photoPreviewInitials');
            if (initials) initials.style.display = 'none';

            let img = document.getElementById('photoPreview');
            if (!img) {
                img = document.createElement('img');
                img.id = 'photoPreview';
                img.alt = 'Profile';
                img.style.cssText = 'width:100%;height:100%;object-fit:cover;';
                wrap.insertBefore(img, wrap.querySelector('label'));
            }
            img.src = e.target.result;
        };
        reader.readAsDataURL(file);

        trainerSavePhotoBtn.style.display = 'inline-block';
    });
}

function trainerUploadPhoto() {
    if (!trainerSelectedFile) return;

    const formData = new FormData();
    formData.append('upload_photo', '1');
    formData.append('profile_photo', trainerSelectedFile);
    formData.append('csrf_token', '<?php echo csrf_token(); ?>');

    trainerSavePhotoBtn.disabled = true;
    trainerSavePhotoBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Saving...';

    fetch('my_profile.php', {
        method: 'POST',
        body: formData,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            showPhotoAlert(data.message, 'success');
            // the sidebar profile card (dashboard.php) shows the new photo right away
            const sbAvatar = document.getElementById('sidebarProfileAvatar');
            if (sbAvatar && data.photo_url) {
                const sbImg = document.createElement('img');
                sbImg.src = data.photo_url; sbImg.alt = '';
                sbAvatar.innerHTML = '';
                sbAvatar.appendChild(sbImg);
            }
            trainerSavePhotoBtn.style.display = 'none';
            trainerSavePhotoBtn.disabled = false;
            trainerSavePhotoBtn.innerHTML = '<i class="fas fa-save me-1"></i>Save';
            trainerSelectedFile = null;
        } else {
            showPhotoAlert(data.error || 'Upload failed.', 'danger');
            trainerSavePhotoBtn.disabled = false;
            trainerSavePhotoBtn.innerHTML = '<i class="fas fa-save me-1"></i>Save';
        }
    })
    .catch(() => {
        showPhotoAlert('Upload error. Please try again.', 'danger');
        trainerSavePhotoBtn.disabled = false;
        trainerSavePhotoBtn.innerHTML = '<i class="fas fa-save me-1"></i>Save';
    });
}

function showPhotoAlert(message, type) {
    const container = document.getElementById('photoAlertContainer');
    if (!container) return;
    container.innerHTML = `
        <div class="alert alert-${type} alert-dismissible fade show mb-3">
            <i class="fas fa-${type === 'success' ? 'check-circle' : 'exclamation-circle'} me-2"></i>
            ${message}
            <button type="button" class="btn-close" onclick="this.closest('.alert').remove()"></button>
        </div>`;
    setTimeout(() => { container.innerHTML = ''; }, 5000);
}

// ============================================
// CHANGE PASSWORD (email-code verification)
// ============================================
function requestPasswordCode() {
    fetch('change_password.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'request_code' })
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            Swal.fire({ title: 'Code Sent', text: data.message, icon: 'success', confirmButtonColor: '#dc3545' });
            document.getElementById('pwStep1').style.display = 'none';
            document.getElementById('pwStep2').style.display = 'block';
        } else {
            Swal.fire({ title: 'Error', text: data.message || 'Failed to send code.', icon: 'error', confirmButtonColor: '#dc3545' });
        }
    })
    .catch(() => { Swal.fire({ title: 'Error', text: 'Network error. Please try again.', icon: 'error', confirmButtonColor: '#dc3545' }); });
}

function verifyPasswordCode() {
    const code = document.getElementById('pw_code').value.trim();
    if (!code) {
        Swal.fire({ title: 'Missing code', text: 'Please enter the verification code.', icon: 'warning', confirmButtonColor: '#dc3545' });
        return;
    }

    fetch('change_password.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'verify_code', code: code })
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            document.getElementById('pwStep2').style.display = 'none';
            document.getElementById('pwStep3').style.display = 'block';
        } else {
            Swal.fire({ title: 'Invalid Code', text: data.message || 'Invalid or expired code.', icon: 'error', confirmButtonColor: '#dc3545' });
        }
    })
    .catch(() => { Swal.fire({ title: 'Error', text: 'Network error. Please try again.', icon: 'error', confirmButtonColor: '#dc3545' }); });
}

function submitNewPassword() {
    const newPass = document.getElementById('new_password').value;
    const confirm = document.getElementById('confirm_password').value;

    // Same rules as the server (includes/password_policy.php); the box outlines what's missing
    const miss = window.jcPasswordRules ? jcPasswordRules.check(document.getElementById('new_passwordRules'))
               : (!newPass || !confirm ? 'Please fill in all fields.' : newPass !== confirm ? 'New passwords do not match.' : '');
    if (miss) {
        Swal.fire({ title: 'Check your new password', text: miss, icon: 'warning', confirmButtonColor: '#dc3545' });
        return;
    }

    fetch('change_password.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'change_password', new: newPass, confirm: confirm })
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            Swal.fire({ title: 'Password Changed', text: 'Your password has been updated successfully.', icon: 'success', confirmButtonColor: '#dc3545' });
            document.getElementById('pw_code').value = '';
            document.getElementById('new_password').value = '';
            document.getElementById('confirm_password').value = '';
            if (window.jcPasswordRules) jcPasswordRules.refresh(document.getElementById('new_passwordRules'));
            document.getElementById('pwStep3').style.display = 'none';
            document.getElementById('pwStep1').style.display = 'block';
        } else {
            Swal.fire({ title: 'Error', text: data.message || 'Failed to change password.', icon: 'error', confirmButtonColor: '#dc3545' });
        }
    })
    .catch(() => { Swal.fire({ title: 'Error', text: 'Network error. Please try again.', icon: 'error', confirmButtonColor: '#dc3545' }); });
}
</script>
<?php
// Legacy Child-Panel Redirect: Seamlessly forwards to unified /spyadmin/upi panel
if (!empty($_GET['t'])) {
    header("Location: ../upi?t=" . urlencode($_GET['t']));
    exit;
}
header("Location: ../upi");
exit;
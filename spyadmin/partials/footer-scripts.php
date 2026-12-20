<!-- <script>
// Auto logout after 30 minutes (example: now set to 1 minute for testing)
(function() {
    let logoutTimer;
    const logoutAfter = 150 * 60 * 1000; // 1 min in milliseconds

    function resetTimer() {
        clearTimeout(logoutTimer);
        logoutTimer = setTimeout(showLogoutAlert, logoutAfter);
    }

    function showLogoutAlert() {
        Swal.fire({
            title: "Session Expired",
            text: "You have been logged out due to inactivity.",
            icon: "warning",
            confirmButtonText: "OK",
            confirmButtonColor: "#d33",
            allowOutsideClick: false
        }).then(() => {
            window.location.href = "logout.php"; 
        });
    }

    // Reset timer on activity
    window.onload = resetTimer;
    document.onmousemove = resetTimer;
    document.onkeypress = resetTimer;
    document.onscroll = resetTimer;
    document.onclick = resetTimer;
})();
</script> -->
<!-- Auto logout polling disabled -->
<!-- <script>
document.addEventListener("DOMContentLoaded", () => {
    let failedChecks = 0;
    function checkSession() {
        fetch("/include/session_stream.php", {
            method: "POST",
            headers: { "Content-Type": "application/x-www-form-urlencoded" }
        })
        .then(r => r.json())
        .then(data => {
            if (data && data.active === false) {
                failedChecks++;
                if (failedChecks >= 2) {
                    if (window.Swal) {
                        Swal.fire({
                            icon: "info",
                            title: "Logged Out",
                            text: "Your session has expired or was terminated.",
                            timer: 2000,
                            showConfirmButton: false
                        }).then(() => { window.location = "/"; });
                    } else {
                        if (window.showSpyToast) window.showSpyToast("Session expired. Redirecting...", "warning", 2000);
                        setTimeout(() => { window.location = "/"; }, 1500);
                    }
                }
            } else {
                failedChecks = 0;
            }
        })
        .catch(() => {
            // Temporary network hiccup, do not kick out
        });
    }

    // Poll every 10 seconds (gives browser plenty of time)
    // setInterval(checkSession, 10000);
});
</script> -->


<!-- Vendor js -->
<script src="/assets/js/vendor.min.js"></script>

<!-- App js -->
<script src="/assets/js/app.js"></script>

<!-- SweetAlert2 js -->
<script src="/assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>

<!-- 🌟 Global Unified Modal & Toast Handler -->
<script>
(function() {

    // 🌟 Unified Global Toast Helper
    window.showSpyToast = function(message, type = 'success', duration = 2000) {
        if (window.Swal) {
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: type,
                title: message,
                showConfirmButton: false,
                timer: duration,
                timerProgressBar: true
            });
        }
    };
    window.showToast = window.showSpyToast;
})();
</script>

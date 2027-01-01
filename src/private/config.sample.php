<?php
// Copy this file to config.php and fill it in. It must stay OUTSIDE the web root.
return [
    'setup_key'   => 'CHANGE-ME-to-a-long-random-text', // asked once, to create the first admin
    'update_repo' => 'your-github-user/homemap',        // public GitHub repo that "Update app" installs from

    // Where the inventory is kept: 'local' (private/data on this server) or 'forgejo' (a private git repo).
    'storage'     => 'local',

    // One-click backup to Koofr. Use an application-specific password, never your account password.
    'koofr_email'        => '',
    'koofr_app_password' => '',
    'koofr_folder'       => 'HomeInventory',
    'timezone'           => 'Europe/Vienna',             // for dates in backup file names

    // Backups are encrypted with this. 16+ characters. Keep a copy in your password manager:
    // without it a backup cannot be opened.
    'backup_passphrase'  => '',

    // Admins must use two-factor sign-in (an authenticator app).
    'require_2fa_for_admins' => true,

    // Optional: only install updates that you signed yourself. See "Signed releases" in the README.
    'release_public_key' => '',

    // Only for 'storage' => 'forgejo':
    'forgejo_url' => 'https://repos.codetrunk.eu',
    'repo'        => 'your-user/your-private-repo',
    'branch'      => 'main',
    'token'       => '',
];

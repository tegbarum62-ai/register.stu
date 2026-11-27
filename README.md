# Debre Berhan University Online Student Registration

A responsive HTML/CSS/JavaScript frontend with a PHP 8.1+ and MySQL backend. The requested pages are connected to the JSON API in `api.php`.

## What is included

- New student applications with password-protected accounts and a submission reference.
- Administrator review; approved students without an existing ID receive a generated DBU ID.
- Student login with Student ID or email, application status, personal dashboard, and renewal history.
- Annual renewal for the currently active academic year, with administrator approval.
- Admin summary, student search and editing, application/renewal decisions, department and academic-year management, and CSV report export.
- CSRF-protected state-changing requests, prepared SQL statements, password hashing, role checks, and secure session-cookie settings.

## Run locally

1. Install PHP 8.1 or later with the PDO MySQL extension, MySQL 8+, and a code editor such as Visual Studio Code. XAMPP is one option on Windows; make sure its PHP and MySQL services are available.
2. Open this project folder in VS Code. In phpMyAdmin or a MySQL command line, import `schema.sql`.
3. Edit `config.php` with the MySQL host, database name, user, and password. The supplied values are only suitable for a local XAMPP-style setup; use a separate least-privilege database account for hosting.
4. From a private terminal where PHP is available, run `php create_admin.php`. Choose an administrator username and a unique password of at least 12 characters. On Windows the password is entered in the terminal and may be visible while typing.
5. From this folder, run `php -S localhost:8000` and open `http://localhost:8000`. PHP's built-in server is for local development only. On Windows, run these commands from the VS Code terminal after confirming `php` is on PATH.
6. Sign in with the administrator account at `login.html`. Add departments, add the current academic year, and choose **Set active**. Applicants can then use `register.html`; set the academic year active before students request renewals.

If PHP is missing, install/configure it before trying to open or submit the forms. HTML files may display as static pages, but registration, authentication, and dashboards require PHP and MySQL. Check the PHP/server error log if the API reports a server error.

## Publish online

1. Choose a hosting provider that supports PHP 8.1+, MySQL, HTTPS, and Apache-compatible `.htaccess` (or configure equivalent web-server access rules).
2. Create a production MySQL database and a dedicated database user with only the permissions needed for this application. Import `schema.sql`, then update `config.php` with those credentials. Do not publish database credentials or commit them to a public repository.
3. Upload the site files to the web root over a secure deployment channel. Keep `config.php`, `schema.sql`, `README.md`, and `create_admin.php` inaccessible to HTTP visitors. The included `.htaccess` protects these on Apache; configure equivalent deny rules if the host uses another server. Never expose the development PHP server to the public internet.
4. Enable HTTPS before accepting real student information. Create the first admin through a private SSH terminal using `php create_admin.php`, or provision a `password_hash()` generated password hash securely through the host's private database tools. Do not use a shared or default admin password.
5. Sign in, configure departments and the currently open academic year, and test the complete application, approval, login, renewal, report, and mobile layouts with non-production test data.
6. Set up regular encrypted database backups, PHP/MySQL security updates, and monitoring of server error logs. Use the university's approved hosting, privacy, and student-record retention policies before collecting real records.

## Notes

- The logo and campus images are loaded from the university's official website (`dbu.edu.et`); the interface needs an internet connection to display them. Replace these URLs with locally hosted, university-approved assets if the official website changes its image paths.
- Registration confirmation is shown on screen with an application reference. This project does not send email or SMS; configure an approved mail/SMS provider before promising notifications outside the web page.
- `admin.html`, `students.html`, and `dashboard.html` require an authenticated session and redirect to login when the account role is not permitted.
- The initial database contains no departments, academic years, or admin accounts; configure these as described above.

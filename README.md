# PulseHR — Role-Based Employee HRIS & Leave Management System

## Setup in XAMPP
1. Extract `hris-leave-system` into `C:\xampp\htdocs\hris-leave-system`.
2. In phpMyAdmin (`http://localhost:8080/phpmyadmin`), drop any old `hris_leave_db` database and import the updated `database.sql` (adds `status`, `hr_remarks`, and `audit_logs`).
3. Visit `http://localhost:8080/hris-leave-system/public/login.php` and click **Admin Portal**, **HR Manager Portal**, or **Employee Portal**.

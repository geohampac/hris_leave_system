CREATE DATABASE IF NOT EXISTS hris_leave_db;
USE hris_leave_db;

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    employee_code VARCHAR(30) NOT NULL UNIQUE,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('Admin', 'HR', 'Employee') NOT NULL DEFAULT 'Employee',
    department VARCHAR(80) NOT NULL,
    position VARCHAR(80) NOT NULL DEFAULT 'Staff',
    status ENUM('Active', 'On Leave', 'Inactive') NOT NULL DEFAULT 'Active',
    leave_balance INT NOT NULL DEFAULT 15,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE leave_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    leave_type ENUM('Vacation', 'Sick', 'Emergency') NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    days_count INT NOT NULL,
    reason VARCHAR(255) NOT NULL,
    hr_remarks VARCHAR(255) NULL,
    status ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
    reviewed_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE audit_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    actor_id INT NULL,
    action_title VARCHAR(120) NOT NULL,
    details VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
);

INSERT INTO users (employee_code, full_name, email, password_hash, role, department, position, status, leave_balance) VALUES
('EMP-001', 'Admin User', 'admin@hris.local', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Admin', 'IT & Systems', 'System Administrator', 'Active', 20),
('EMP-002', 'Clara Reyes', 'hr@hris.local', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'HR', 'Human Resources', 'HR Manager', 'Active', 18),
('EMP-003', 'Juan Dela Cruz', 'juan@hris.local', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Employee', 'Operations', 'Operations Specialist', 'Active', 15),
('EMP-004', 'Sofia Mendoza', 'sofia@hris.local', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Employee', 'Engineering', 'Frontend Developer', 'Active', 12);

INSERT INTO leave_requests (user_id, leave_type, start_date, end_date, days_count, reason, status) VALUES
(3, 'Vacation', '2026-12-14', '2026-12-16', 3, 'Year-end family trip to Cebu', 'Pending'),
(4, 'Sick', '2026-12-05', '2026-12-06', 2, 'Flu and fever recovery', 'Pending');

INSERT INTO audit_logs (actor_id, action_title, details) VALUES
(1, 'System Initialized', 'HRIS & Leave Management database seeded with default RBAC roles.'),
(3, 'Leave Submitted', 'Juan Dela Cruz requested 3 days of Vacation leave.');

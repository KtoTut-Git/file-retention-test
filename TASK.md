# Test Task: Storing PDF/DOCX Files (received 22.12.2026 23:27 Kyiv, deadline 23.12.2026 23:27 Kyiv)

Also required by the company: provide the AI prompts used and explain the reasoning behind them (how the prompts were structured, why specific instructions were chosen, how they contributed to the final result).

## Task Description
Develop a web application on Laravel + PHP8 for storing PDF and DOCX files with a limited retention period.

## Functional Requirements
- File Upload
  - Asynchronous file uploader (PDF, DOCX) via a web interface.
  - File size limit (e.g., 10MB).
  - Information about uploaded files must be stored in the database.
- CRUD Page
  - A separate page for managing uploaded files.
  - View the list of uploaded files.
  - Delete files manually.
- Automatic File Deletion
  - Files must be automatically deleted 24 hours after upload.
  - After a file is deleted, an email notification should be sent via RabbitMQ to the address specified in .env.
  - Implement sending a message to RabbitMQ; the actual email sending mechanism (SMTP, etc.) is not required.
  - The notification must be sent not only on automatic deletion after 24 hours but also on manual deletion.

## Technical Requirements
- Laravel + PHP8, MySQL, RabbitMQ, Bootstrap + jQuery (frontend)
- Plus: Docker / Docker Compose

## Expected Outcome
- Source code in a repository (GitHub/GitLab/Bitbucket).
- Launch guide in README.md.
- The application must be functional and comply with the described requirements.

(Original is in Russian, same content.)

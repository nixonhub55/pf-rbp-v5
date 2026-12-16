-- Refresh these three shared defaults. Existing department templates stay intact.
-- For matching global templates owned by ftsi, this replaces the document body.
SET NAMES utf8mb4;

DROP TEMPORARY TABLE IF EXISTS rbp_default_document_refresh;
CREATE TEMPORARY TABLE rbp_default_document_refresh AS
SELECT typeCode, deptCode, `name`, htmlContent, createdBy
FROM documentsMaster
WHERE 1 = 0;

INSERT INTO rbp_default_document_refresh (typeCode, deptCode, `name`, htmlContent, createdBy)
VALUES
('CNTOFFR', '0', 'Default Counter Offer',
'<div style="font-family:Arial;line-height:1.55;color:#17243a">
<p style="color:#075985;font-size:13px;font-weight:bold;letter-spacing:1px">OFFER DISCUSSION</p>
<h1 style="color:#123a60;border-bottom:2px solid #0e7490;padding-bottom:10px">Counter Offer</h1>
<p><strong>Subject</strong> &middot; Counter Offer for [Job Title]</p>
<p>Dear [Hiring Manager Name],</p>
<p>Thank you for offering me the [Job Title] position at [Company Name]. I am excited about the role and the opportunity to contribute to [Team or Project].</p>
<p>I would like to propose a base salary of <strong>[Proposed Base Salary and Pay Period]</strong>. The current offer is [Offered Base Salary and Pay Period]. My proposal reflects [Relevant Experience or Achievement] and the responsibilities we discussed.</p>
<p>Would you be available to discuss this adjustment? I remain interested in joining the team and would welcome a conversation about the compensation package.</p>
<p>Thank you for considering my request.</p>
<p>Sincerely,<br>[Candidate Name]<br>[Email Address] &middot; [Phone Number]</p>
</div>', 'ftsi'),
('JBPSTNG', '0', 'Default Job Posting',
'<div style="font-family:Arial;line-height:1.55;color:#17243a">
<p style="color:#075985;font-size:13px;font-weight:bold;letter-spacing:1px">CAREER OPPORTUNITY</p>
<h1 style="color:#123a60;border-bottom:2px solid #0e7490;padding-bottom:10px">$position</h1>
<p style="background-color:#edf6fa;padding:12px">
<strong>Department</strong> &middot; $deptName<br>
<strong>Location</strong> &middot; $location<br>
<strong>Employment type</strong> &middot; [Employment Type]<br>
<strong>Salary range</strong> &middot; [Currency, Range, and Pay Period]<br>
<strong>Posting date</strong> &middot; $today
</p>
<h2 style="color:#123a60">About the role</h2>
<p>Join [Company Name] as [Role Summary]. In this role, you will [Primary Outcome] and work with [Team or Stakeholders].</p>
<h2 style="color:#123a60">What you will do</h2>
<ul><li>[Primary Responsibility]</li><li>[Key Deliverable]</li><li>[Collaboration or Reporting Responsibility]</li></ul>
<h2 style="color:#123a60">What you will bring</h2>
<ul><li>[Required Experience or Qualification]</li><li>[Required Skill or Certification]</li><li>[Preferred Qualification, if Applicable]</li></ul>
<h2 style="color:#123a60">How to apply</h2>
<p>Submit your [Required Application Materials] through [Application Link or Email] by <strong>[Application Deadline]</strong>. If applying by email, use the subject line <strong>$position &ndash; [Applicant Name]</strong>.</p>
</div>', 'ftsi'),
('WLCMPCK', '0', 'Default Welcome Pack',
'<div style="font-family:Arial;line-height:1.55;color:#17243a">
<p style="color:#075985;font-size:13px;font-weight:bold;letter-spacing:1px">NEW EMPLOYEE ONBOARDING</p>
<h1 style="color:#123a60;border-bottom:2px solid #0e7490;padding-bottom:10px">Welcome to [Company Name]</h1>
<p>Hi $appFullname,</p>
<p>We are glad you are joining us as [Job Title]. Here is what to expect on your first day and how to prepare.</p>
<h2 style="color:#123a60">Your first day</h2>
<p style="background-color:#edf6fa;padding:12px">
<strong>When</strong> &middot; [Start Date] at [Start Time and Time Zone]<br>
<strong>Where</strong> &middot; [Office Address, Check-in Desk, or Meeting Link]<br>
<strong>Who will meet you</strong> &middot; [Manager or Onboarding Contact]
</p>
<h2 style="color:#123a60">Before you start</h2>
<ul><li>Review [Onboarding Schedule or Welcome Pack Link].</li><li>Complete [Required Forms or Pre-start Tasks] by [Due Date].</li><li>Have [Required Documents or Equipment] ready for your first day.</li></ul>
<h2 style="color:#123a60">Questions?</h2>
<p>Contact [HR Contact Name] at [HR Email or Phone] if you need help before your start date. We look forward to meeting you.</p>
<p>Warm regards,<br>[Sender Name]<br>[People Team or Sender Title]</p>
</div>', 'ftsi');

START TRANSACTION;

UPDATE documentsMaster AS existing
JOIN rbp_default_document_refresh AS defaults
  ON defaults.typeCode = existing.typeCode
 AND defaults.deptCode = existing.deptCode
 AND defaults.`name` = existing.`name`
 AND defaults.createdBy = existing.createdBy
SET existing.htmlContent = defaults.htmlContent;

INSERT INTO documentsMaster (typeCode, deptCode, `name`, htmlContent, createdBy)
SELECT defaults.typeCode, defaults.deptCode, defaults.`name`, defaults.htmlContent, defaults.createdBy
FROM rbp_default_document_refresh AS defaults
WHERE NOT EXISTS (
    SELECT 1
    FROM documentsMaster AS existing
    WHERE existing.typeCode = defaults.typeCode
      AND existing.deptCode = defaults.deptCode
      AND existing.`name` = defaults.`name`
);

COMMIT;
DROP TEMPORARY TABLE rbp_default_document_refresh;

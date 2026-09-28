## Description
<!-- Describe the changes introduced by this PR -->

## Related Issue
<!-- Link to the Jira ticket -->
Ticket: [PRE-XXXX](https://payplug.atlassian.net/browse/PRE-XXXX)

## Type of Change
<!-- At least one required — replace [ ] with [x] -->
[ ] 🐛 Bug fix
[ ] ✨ New feature
[ ] 💥 Breaking change
[ ] ♻️ Refactor
[ ] 🔧 Configuration / CI
[ ] 📝 Documentation update

---

## ✅ Quality Checklist

### Testing
- [ ] I have verified these changes locally on a WordPress + WooCommerce + FunnelKit environment (see SPEC-TECHNIQUE.md for the reference versions and setup).
- [ ] `CHANGELOG.md` is up to date with this change.

### CI/CD Deployment Context
- [ ] The CI pipeline (`.github/workflows/ci.yml`) passes and produces the expected zip for the target branch (`develop`/`release/**` → QA, `main` → production).
- [ ] If this PR changes the QA/production switch (`.env.example`, `mu-plugins/payplug-env-switch.php`, `.github/workflows/ci.yml`), both the QA and production zips were checked.

---

## Screenshots (if applicable)
<!-- Add screenshots or screen recordings if relevant -->

## Notes for Reviewer
<!-- Anything specific the reviewer should pay attention to -->

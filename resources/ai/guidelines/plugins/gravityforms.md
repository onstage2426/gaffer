## Forms (Gravity Forms, headless)

The theme writes each form's markup (`views/forms/{title slug}.twig`, fields sent by **Admin
Field Label** as `fields[naam]`, no form or field IDs in the theme); Gravity Forms validates,
stores, mails and runs feeds; its frontend, styles and captchas aren't used. Every form posts to
Gaffer's `Form` action. Building or changing one, a theme's own form (`Spam::check()`) and
testing one (spam answers look sent): the `gaffer-form` skill.

- **Gaffer writes what it checks:** `{{ include('@gaffer/forms/meta.twig', { form: form }, with_context = false) }}`
  inside every `<form>` (form name, honeypot, Turnstile), never written by hand.

// EA-6 (A-03): the avatar's initials are drawn by CSS (.dh-avatar::before reads --dh-initials) instead of being text inside the account
// button, so the button's accessible name is the only text it has (WCAG 2.5.3, axe label-content-name-mismatch). The platform layout
// puts the letters on <body data-initials>; the layout itself carries no inline style.
const letters = document.body?.dataset.initials;

if (letters) {
    document.documentElement.style.setProperty('--dh-initials', JSON.stringify(letters));
}

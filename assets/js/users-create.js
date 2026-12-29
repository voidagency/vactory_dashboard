/**
 * @file
 * Account creation page of the dashboard.
 *
 * Sends the account to the create route in POST (JSON); the CSRF token is
 * added by csrf-fetch.js. The server checks the roles and the fields again.
 */
function createUserPage(props) {
  return {
    roles: JSON.parse(props.roles || '{}') || {},
    user: {
      name: '',
      email: '',
      password: '',
      passwordConfirm: '',
      notify: false,
      roles: [],
      status: true,
      fields: {},
    },
    errors: {},
    isSaving: false,
    validate() {
      this.errors = {};
      if (!this.user.name || this.user.name.length < 4) {
        this.errors.name = 'Le nom doit comporter au moins 4 caractères.';
      }
      if (!this.user.email || !this.user.email.match(/^\S+@\S+\.\S+$/)) {
        this.errors.email = 'Adresse email invalide.';
      }
      if (this.user.password && this.user.password.length < 8) {
        this.errors.password = 'Le mot de passe doit comporter au moins 8 caractères.';
      }
      else if (this.user.password !== this.user.passwordConfirm) {
        this.errors.password = 'Les mots de passe ne correspondent pas.';
      }
      return Object.keys(this.errors).length === 0;
    },
    async save() {
      if (!this.validate()) {
        return;
      }
      this.isSaving = true;
      try {
        const response = await fetch(drupalSettings.vactoryDashboard.createPath, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
          },
          body: JSON.stringify({
            name: this.user.name,
            email: this.user.email,
            password: this.user.password,
            notify: this.user.password ? this.user.notify : true,
            roles: Array.isArray(this.user.roles) ? [...this.user.roles] : [],
            status: this.user.status,
            fields: this.user.fields,
          }),
        });
        const result = await response.json().catch(() => ({}));
        if (response.ok) {
          if (result.warning) {
            // The account exists: say why no mail was sent, then go back.
            window.alert(result.warning);
          }
          window.location.href = drupalSettings.vactoryDashboard.listPath;
          return;
        }
        const errorData = result;
        this.errors = errorData.errors || { form: errorData.message || 'Erreur lors de la création du compte.' };
      } catch (error) {
        this.errors = { form: 'Erreur réseau.' };
      }
      this.isSaving = false;
    },
  };
}

document.addEventListener('alpine:init', () => {
  Alpine.data('createUserPage', createUserPage);
});

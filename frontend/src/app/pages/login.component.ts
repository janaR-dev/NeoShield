import { Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { AuthService } from '../core/auth.service';
import { ApiService } from '../core/api.service';
import { ToastService } from '../core/toast.service';
import { I18nService } from '../core/i18n.service';
import { TranslatePipe } from '../core/i18n.pipes';

interface DemoAccount {
  email: string;
  role: string;
}

@Component({
  selector: 'app-login',
  standalone: true,
  imports: [FormsModule, TranslatePipe],
  template: `
    <div class="login">
      <section class="login__brand">
        <div class="login__logo">
          <span class="mark">NS</span>
          <div>
            <p class="name">NeoShield</p>
            <p class="tag">{{ 'Intelligent Surveillance. Safer Beginnings.' | t }}</p>
          </div>
        </div>
        <h1>{{ 'Infection surveillance for the neonatal unit, in one place.' | t }}</h1>
        <p class="lead">
          {{ 'NeoShield links laboratory findings, nursing records, device days and incident reports into reviewable surveillance signals for your IPC team. It supports human decisions; it never diagnoses an infant.' | t }}
        </p>
        <ul class="points">
          <li><strong>{{ 'Configurable rules' | t }}</strong> {{ 'turn raw records into signals for review.' | t }}</li>
          <li><strong>{{ 'Explainable anomaly detection' | t }}</strong> {{ 'on aggregated weekly indicators.' | t }}</li>
          <li><strong>{{ 'Full investigation workflow' | t }}</strong> {{ 'with corrective actions and audit trail.' | t }}</li>
          <li><strong>{{ 'Role-based access' | t }}</strong> {{ 'for IPC, doctors, nurses, laboratory staff and managers.' | t }}</li>
        </ul>
        <p class="synthetic">{{ 'Demonstration environment. All records are synthetic.' | t }}</p>
      </section>

      <section class="login__panel">
        <div class="login__card">
          <div class="login__lang">
            <button class="lang-btn" type="button" (click)="i18n.toggle()" [attr.aria-label]="i18n.t('shell.language')">
              {{ i18n.isArabic() ? 'English' : 'العربية' }}
            </button>
          </div>
          <h2>{{ 'Sign in' | t }}</h2>
          <p class="muted small">{{ 'Use your NeoShield account.' | t }}</p>

          @if (error()) {
            <div class="alert">{{ error() }}</div>
          }

          <form (ngSubmit)="submit()">
            <label class="field">
              {{ 'Email address' | t }}
              <input class="input" type="email" name="email" [(ngModel)]="email" required autocomplete="username" />
            </label>
            <label class="field">
              {{ 'Password' | t }}
              <input class="input" type="password" name="password" [(ngModel)]="password" required autocomplete="current-password" />
            </label>
            <button class="btn" type="submit" [disabled]="busy()">
              {{ (busy() ? 'Signing in…' : 'Sign in') | t }}
            </button>
          </form>

          <div class="divider"></div>
          <p class="muted small">{{ demoText() }}</p>
          <div class="demo">
            @for (account of demoAccounts; track account.email) {
              <button type="button" class="demo__item" (click)="useAccount(account)">
                <strong>{{ account.role | t }}</strong>
                <span>{{ account.email }}</span>
              </button>
            }
          </div>
          <p class="muted small reset">
            {{ 'Forgot your password? Ask your system administrator, or use the reset endpoint in the API documentation.' | t }}
          </p>
        </div>
      </section>
    </div>
  `,
  styles: [
    `
      .login {
        min-height: 100vh;
        display: grid;
        grid-template-columns: 1.1fr 0.9fr;
        background: var(--bg);
      }
      .login__brand {
        background: linear-gradient(150deg, #0b2545 0%, #103a63 55%, #0e6b63 100%);
        color: #e2eefb;
        padding: 56px 56px;
        display: flex;
        flex-direction: column;
        justify-content: center;
        gap: 18px;
      }
      .login__brand h1 {
        color: #fff;
        font-size: 30px;
        max-width: 520px;
      }
      .login__logo {
        display: flex;
        align-items: center;
        gap: 12px;
        margin-bottom: 10px;
      }
      .mark {
        width: 42px;
        height: 42px;
        border-radius: 11px;
        background: linear-gradient(135deg, #2dd4bf, #38bdf8);
        color: #042f2e;
        display: grid;
        place-items: center;
        font-weight: 800;
      }
      .name {
        font-size: 20px;
        font-weight: 700;
        color: #fff;
        margin: 0;
      }
      .tag {
        font-size: 11px;
        letter-spacing: 0.07em;
        text-transform: uppercase;
        color: #8fb3d9;
        margin: 2px 0 0;
      }
      .lead {
        max-width: 540px;
        line-height: 1.65;
        font-size: 14px;
        color: #c9dcf0;
      }
      .points {
        margin: 4px 0 0;
        padding-left: 18px;
        color: #c9dcf0;
        font-size: 13px;
        line-height: 1.9;
      }
      .points strong {
        color: #fff;
      }
      .synthetic {
        font-size: 11px;
        color: #8fb3d9;
        margin-top: 12px;
      }
      .login__panel {
        display: grid;
        place-items: center;
        padding: 32px 24px;
      }
      .login__card {
        width: min(420px, 100%);
        background: #fff;
        border: 1px solid var(--line);
        border-radius: 16px;
        box-shadow: var(--shadow-md);
        padding: 26px 26px 22px;
      }
      h2 {
        font-size: 21px;
      }
      form {
        display: flex;
        flex-direction: column;
        gap: 12px;
        margin-top: 14px;
      }
      form .btn {
        justify-content: center;
        margin-top: 4px;
      }
      .alert {
        background: #fef2f2;
        border: 1px solid #fecaca;
        color: #991b1b;
        font-size: 12.5px;
        border-radius: 8px;
        padding: 9px 11px;
        margin: 10px 0 0;
      }
      .demo {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 8px;
        margin: 8px 0 0;
      }
      .login__lang {
        display: flex;
        justify-content: flex-end;
        margin-bottom: 6px;
      }
      .demo__item {
        text-align: start;
        border: 1px solid var(--line);
        border-radius: 9px;
        background: #f8fbfe;
        padding: 8px 10px;
        cursor: pointer;
        display: flex;
        flex-direction: column;
        gap: 2px;
      }
      .demo__item strong {
        font-size: 11.5px;
        color: var(--navy);
      }
      .demo__item span {
        font-size: 10.5px;
        color: var(--muted);
        overflow: hidden;
        text-overflow: ellipsis;
      }
      .demo__item:hover {
        border-color: var(--teal);
      }
      .reset {
        margin: 14px 0 0;
      }
      @media (max-width: 900px) {
        .login {
          grid-template-columns: 1fr;
        }
        .login__brand {
          padding: 34px 24px;
        }
        .points {
          display: none;
        }
      }
    `,
  ],
})
export class LoginComponent {
  private auth = inject(AuthService);
  private api = inject(ApiService);
  private router = inject(Router);
  private toast = inject(ToastService);
  readonly i18n = inject(I18nService);

  email = '';
  password = '';
  readonly busy = signal(false);
  readonly error = signal('');

  readonly demoAccounts: DemoAccount[] = [
    { email: 'ipc@neoshield.demo', role: 'IPC Officer' },
    { email: 'doctor@neoshield.demo', role: 'Neonatologist' },
    { email: 'nurse@neoshield.demo', role: 'Nurse' },
    { email: 'lab@neoshield.demo', role: 'Laboratory' },
    { email: 'manager@neoshield.demo', role: 'NICU Manager' },
    { email: 'admin@neoshield.demo', role: 'Administrator' },
  ];

  demoText(): string {
    return this.i18n.fill('Demo accounts (password {password})', { password: 'NeoShield#2026' });
  }

  useAccount(account: DemoAccount): void {
    this.email = account.email;
    this.password = 'NeoShield#2026';
  }

  submit(): void {
    this.error.set('');
    if (!this.email || !this.password) {
      this.error.set(this.i18n.t('Enter your email address and password.'));
      return;
    }
    this.busy.set(true);
    this.auth.login(this.email.trim(), this.password).subscribe({
      next: (session) => {
        this.busy.set(false);
        this.toast.success(this.i18n.fill('Welcome, {name}.', { name: session.user.full_name }));
        void this.router.navigate(['/dashboard']);
      },
      error: (error: unknown) => {
        this.busy.set(false);
        this.error.set(this.api.errorMessage(error));
      },
    });
  }
}

import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { AuthService } from '../core/auth.service';
import { ApiService } from '../core/api.service';
import { I18nService } from '../core/i18n.service';
import { DateTextPipe } from '../core/i18n.pipes';
import { title } from '../core/utils';

interface NavItem {
  labelKey: string;
  path: string;
  icon: string;
  permissions: string[];
  groupKey: string;
}

interface Notification {
  id: number;
  title: string;
  body: string;
  link: string | null;
  is_read: number;
  created_at: string;
}

@Component({
  selector: 'app-shell',
  standalone: true,
  imports: [RouterOutlet, RouterLink, RouterLinkActive, DateTextPipe],
  template: `
    <div class="shell">
      <aside class="sidebar" [class.sidebar--open]="menuOpen()">
        <div class="brand">
          <span class="brand__mark">NS</span>
          <div>
            <p class="brand__name">NeoShield</p>
            <p class="brand__tag">{{ t('shell.tag') }}</p>
          </div>
        </div>

        @for (group of groups(); track group.name) {
          <p class="nav-group">{{ group.name }}</p>
          @for (item of group.items; track item.path) {
            <a class="nav-link" [routerLink]="item.path" routerLinkActive="nav-link--active" (click)="menuOpen.set(false)">
              <span class="nav-icon">{{ item.icon }}</span>{{ t(item.labelKey) }}
            </a>
          }
        }

        <div class="sidebar__foot">
          <p>{{ t('shell.data') }}</p>
          <p>{{ t('shell.disclaimer') }}</p>
        </div>
      </aside>

      <div class="main">
        <header class="topbar">
          <div class="topbar__context">
            <strong>{{ user()?.facility_name || t('shell.allFacilities') }}</strong>
            @if (user()?.nicu_name) {
              <span> · {{ user()?.nicu_name }}</span>
            }
          </div>
          <div class="topbar__actions">
            <button class="lang-btn" type="button" (click)="i18n.toggle()" [attr.aria-label]="t('shell.language')">
              {{ i18n.isArabic() ? 'English' : 'العربية' }}
            </button>
            <button class="icon-btn" type="button" (click)="toggleNotifications()" [attr.aria-label]="t('shell.notifications')">
              ✉
              @if (unread() > 0) {
                <span class="icon-btn__count">{{ unread() }}</span>
              }
            </button>
            <div class="user-chip">
              <span class="user-chip__avatar">{{ initials() }}</span>
              <div>
                <p class="user-chip__name">{{ user()?.full_name }}</p>
                <p class="user-chip__role">{{ user()?.role_name }}</p>
              </div>
            </div>
            <button class="btn btn--ghost btn--sm" type="button" (click)="signOut()">{{ t('shell.signOut') }}</button>
            <button class="icon-btn hamburger" type="button" (click)="menuOpen.set(!menuOpen())" [attr.aria-label]="t('shell.menu')">☰</button>
          </div>
        </header>

        <router-outlet />
      </div>
    </div>

    @if (drawerOpen()) {
      <div class="overlay" (click)="drawerOpen.set(false)"></div>
      <aside class="drawer">
        <div class="drawer__head">
          <h2>{{ t('shell.notifications') }}</h2>
          <div class="btn-row">
            <button class="btn btn--ghost btn--sm" type="button" (click)="markAll()">{{ t('shell.markAll') }}</button>
            <button class="icon-btn" type="button" (click)="drawerOpen.set(false)" [attr.aria-label]="t('shell.close')">×</button>
          </div>
        </div>
        <div class="drawer__body">
          @if (notifications().length === 0) {
            <p class="empty-state">{{ t('shell.noNotifications') }}</p>
          }
          @for (note of notifications(); track note.id) {
            <button type="button" class="notification" [class.notification--unread]="note.is_read === 0"
              (click)="openNotification(note)" style="text-align:left; cursor:pointer">
              <p class="notification__title">{{ note.title }}</p>
              <p class="muted small" style="margin:0">{{ note.body }}</p>
              <p class="notification__time">{{ note.created_at | nsDate:'datetime' }}</p>
            </button>
          }
        </div>
      </aside>
    }
  `,
})
export class ShellComponent implements OnInit {
  private auth = inject(AuthService);
  private api = inject(ApiService);
  private router = inject(Router);
  readonly i18n = inject(I18nService);

  readonly user = this.auth.user;
  readonly menuOpen = signal(false);
  readonly drawerOpen = signal(false);
  readonly notifications = signal<Notification[]>([]);
  readonly unread = signal(0);

  readonly initials = computed(() => {
    const name = this.auth.user()?.full_name ?? '';
    return name
      .split(' ')
      .filter((part) => part.length > 0 && !part.endsWith('.'))
      .slice(0, 2)
      .map((part) => part[0]?.toUpperCase() ?? '')
      .join('');
  });

  private readonly navItems: NavItem[] = [
    { labelKey: 'nav.overview', path: '/dashboard', icon: '▤', permissions: ['dashboard.read'], groupKey: 'group.start' },
    { labelKey: 'nav.patients', path: '/patients', icon: '♥', permissions: ['patients.read'], groupKey: 'group.clinical' },
    { labelKey: 'nav.labs', path: '/labs', icon: '⚗', permissions: ['labs.read'], groupKey: 'group.clinical' },
    { labelKey: 'nav.documentation', path: '/documentation', icon: '✎', permissions: ['observations.read'], groupKey: 'group.clinical' },
    { labelKey: 'nav.surveillance', path: '/surveillance', icon: '◉', permissions: ['surveillance.read'], groupKey: 'group.surveillance' },
    { labelKey: 'nav.alerts', path: '/alerts', icon: '⚠', permissions: ['alerts.read'], groupKey: 'group.surveillance' },
    { labelKey: 'nav.prevention', path: '/prevention', icon: '✚', permissions: ['prevention.read'], groupKey: 'group.surveillance' },
    { labelKey: 'nav.investigations', path: '/investigations', icon: '⌕', permissions: ['investigations.read'], groupKey: 'group.surveillance' },
    { labelKey: 'nav.ai', path: '/ai-analytics', icon: '✦', permissions: ['ai.read'], groupKey: 'group.analytics' },
    { labelKey: 'nav.reports', path: '/reports', icon: '▣', permissions: ['reports.read'], groupKey: 'group.analytics' },
    { labelKey: 'nav.admin', path: '/admin', icon: '⚙', permissions: ['settings.manage', 'users.manage', 'facilities.manage', 'audit.read'], groupKey: 'group.platform' },
    { labelKey: 'nav.account', path: '/settings', icon: '☺', permissions: [], groupKey: 'group.platform' },
  ];

  readonly groups = computed(() => {
    const visible = this.navItems.filter((item) => item.permissions.length === 0 || this.auth.hasAny(item.permissions));
    const order = ['group.start', 'group.surveillance', 'group.clinical', 'group.analytics', 'group.platform'];
    this.i18n.lang();
    return order
      .map((key) => ({
        name: this.t(key),
        items: visible.filter((item) => item.groupKey === key && (key === 'group.start' ? item.path === '/dashboard' : item.path !== '/dashboard')),
      }))
      .filter((group) => group.items.length > 0);
  });

  t(key: string): string {
    return this.i18n.t(key);
  }

  ngOnInit(): void {
    this.loadNotifications();
  }

  toggleNotifications(): void {
    this.drawerOpen.set(!this.drawerOpen());
    if (this.drawerOpen()) {
      this.loadNotifications();
    }
  }

  openNotification(note: Notification): void {
    if (note.is_read === 0) {
      this.api.post(`/notifications/${note.id}/read`).subscribe(() => this.loadNotifications());
    }
    this.drawerOpen.set(false);
    if (note.link) {
      void this.router.navigateByUrl(note.link);
    }
  }

  markAll(): void {
    this.api.post('/notifications/read-all').subscribe(() => this.loadNotifications());
  }

  signOut(): void {
    this.auth.logout();
  }

  label(value: string): string {
    return title(value);
  }

  private loadNotifications(): void {
    this.api.get<{ data: Notification[]; unread: number }>('/notifications').subscribe({
      next: (response) => {
        this.notifications.set(response.data);
        this.unread.set(response.unread);
      },
      error: () => undefined,
    });
  }
}

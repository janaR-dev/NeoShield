import { Injectable, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Router } from '@angular/router';
import { Observable, tap } from 'rxjs';
import { API_BASE } from './api.config';
import { Session, UserProfile } from './models';

const TOKEN_KEY = 'neoshield.token';
const USER_KEY = 'neoshield.user';
const PERMISSIONS_KEY = 'neoshield.permissions';

@Injectable({ providedIn: 'root' })
export class AuthService {
  readonly user = signal<UserProfile | null>(this.readUser());
  readonly permissions = signal<string[]>(this.readPermissions());
  readonly token = signal<string | null>(localStorage.getItem(TOKEN_KEY));

  constructor(private http: HttpClient, private router: Router) {}

  login(email: string, password: string): Observable<Session> {
    return this.http.post<Session>(`${API_BASE}/auth/login`, { email, password }).pipe(
      tap((session) => {
        localStorage.setItem(TOKEN_KEY, session.token);
        localStorage.setItem(USER_KEY, JSON.stringify(session.user));
        localStorage.setItem(PERMISSIONS_KEY, JSON.stringify(session.permissions));
        this.token.set(session.token);
        this.user.set(session.user);
        this.permissions.set(session.permissions);
      }),
    );
  }

  logout(redirect = true): void {
    if (this.token()) {
      this.http.post(`${API_BASE}/auth/logout`, {}).subscribe({
        next: () => undefined,
        error: () => undefined,
      });
    }
    localStorage.removeItem(TOKEN_KEY);
    localStorage.removeItem(USER_KEY);
    localStorage.removeItem(PERMISSIONS_KEY);
    this.token.set(null);
    this.user.set(null);
    this.permissions.set([]);
    if (redirect) {
      void this.router.navigate(['/login']);
    }
  }

  has(permission: string): boolean {
    return this.permissions().includes(permission);
  }

  hasAny(permissions: string[]): boolean {
    return permissions.some((permission) => this.has(permission));
  }

  isSignedIn(): boolean {
    return this.token() !== null;
  }

  private readUser(): UserProfile | null {
    const raw = localStorage.getItem(USER_KEY);
    if (!raw) {
      return null;
    }
    try {
      return JSON.parse(raw) as UserProfile;
    } catch {
      return null;
    }
  }

  private readPermissions(): string[] {
    const raw = localStorage.getItem(PERMISSIONS_KEY);
    if (!raw) {
      return [];
    }
    try {
      return JSON.parse(raw) as string[];
    } catch {
      return [];
    }
  }
}

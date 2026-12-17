import { Injectable } from '@angular/core';
import { HttpClient, HttpParams, HttpErrorResponse } from '@angular/common/http';
import { Observable, throwError } from 'rxjs';
import { catchError } from 'rxjs/operators';
import { API_BASE } from './api.config';

/** Thin wrapper around HttpClient that builds query strings and normalises errors. */
@Injectable({ providedIn: 'root' })
export class ApiService {
  constructor(private http: HttpClient) {}

  get<T>(path: string, params: Record<string, unknown> = {}): Observable<T> {
    return this.http
      .get<T>(`${API_BASE}${path}`, { params: this.buildParams(params) })
      .pipe(catchError(this.handle));
  }

  post<T>(path: string, body: unknown = {}): Observable<T> {
    return this.http.post<T>(`${API_BASE}${path}`, body).pipe(catchError(this.handle));
  }

  put<T>(path: string, body: unknown = {}): Observable<T> {
    return this.http.put<T>(`${API_BASE}${path}`, body).pipe(catchError(this.handle));
  }

  /** Downloads a report as text (CSV) or a blob URL (PDF). */
  download(path: string, format: 'csv' | 'pdf', params: Record<string, unknown> = {}): Observable<Blob> {
    const query = this.buildParams({ ...params, format });
    return this.http
      .get(`${API_BASE}${path}`, { params: query, responseType: 'blob' })
      .pipe(catchError(this.handle));
  }

  errorMessage(error: unknown): string {
    if (error instanceof HttpErrorResponse) {
      const body: unknown = error.error;
      if (body && typeof body === 'object' && 'error' in body) {
        return String((body as { error: unknown }).error);
      }
      if (error.status === 0) {
        return 'The API is not reachable. Check that the PHP server is running on port 8080.';
      }
      return `Request failed (${error.status}).`;
    }
    return 'Something went wrong.';
  }

  private buildParams(params: Record<string, unknown>): HttpParams {
    let httpParams = new HttpParams();
    for (const [key, value] of Object.entries(params)) {
      if (value !== null && value !== undefined && value !== '') {
        httpParams = httpParams.set(key, String(value));
      }
    }
    return httpParams;
  }

  private handle = (error: HttpErrorResponse) => throwError(() => error);
}

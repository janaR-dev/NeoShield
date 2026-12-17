import { Component, inject } from '@angular/core';
import { ToastService } from '../core/toast.service';

@Component({
  selector: 'app-toast',
  standalone: true,
  template: `
    <div class="toasts" aria-live="polite">
      @for (toast of toasts.items(); track toast.id) {
        <div class="toast" [class]="'toast toast--' + toast.tone">
          <span>{{ toast.text }}</span>
          <button type="button" (click)="toasts.dismiss(toast.id)" aria-label="Dismiss">×</button>
        </div>
      }
    </div>
  `,
  styles: [
    `
      .toasts {
        position: fixed;
        right: 18px;
        bottom: 18px;
        display: flex;
        flex-direction: column;
        gap: 10px;
        z-index: 90;
        max-width: 380px;
      }
      .toast {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 12px;
        padding: 12px 14px;
        border-radius: 10px;
        font-size: 13px;
        color: #fff;
        background: var(--navy);
        box-shadow: var(--shadow-md);
      }
      .toast--success {
        background: #0f766e;
      }
      .toast--error {
        background: #b91c1c;
      }
      .toast--info {
        background: #1e3a8a;
      }
      button {
        background: transparent;
        border: 0;
        color: inherit;
        font-size: 18px;
        line-height: 1;
        cursor: pointer;
      }
    `,
  ],
})
export class ToastComponent {
  readonly toasts = inject(ToastService);
}

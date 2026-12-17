import { Pipe, PipeTransform, inject } from '@angular/core';
import { I18nService } from './i18n.service';
import { fmtDate, fmtDateTime } from './utils';

/** Translate an English UI string into the active language. */
@Pipe({ name: 't', standalone: true, pure: false })
export class TranslatePipe implements PipeTransform {
  private i18n = inject(I18nService);

  transform(value: string | null | undefined): string {
    return value ? this.i18n.t(value) : '';
  }
}

/** Show a date in the active language, so the day and month keep their order. */
@Pipe({ name: 'nsDate', standalone: true, pure: false })
export class DateTextPipe implements PipeTransform {
  private i18n = inject(I18nService);

  transform(value: string | null | undefined, mode: 'date' | 'datetime' = 'date'): string {
    return mode === 'datetime' ? fmtDateTime(value, this.i18n.lang()) : fmtDate(value, this.i18n.lang());
  }
}

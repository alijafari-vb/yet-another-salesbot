import { icon } from './icons.js?v=0.0.52';

// The primary app uses the hash router. Storefronts resolve these same links in their own session.
export function homeShortcuts(support = true) {
    return `<div class="action-grid home-action-grid mt-md" role="navigation" aria-label="دسترسی به خدمات">
            <a href="#/buy" class="action-tile home-shortcut-buy">
                ${icon('cart', 'class="ico ico-xl action-icon is-green"')}
                <span class="home-shortcut-copy">
                    <span class="home-shortcut-eyebrow">یک اتصال تازه</span>
                    <span class="home-shortcut-title">خرید اشتراک</span>
                    <span class="home-shortcut-description">پلن مناسب خودت را انتخاب کن</span>
                </span>
                <span class="home-shortcut-go" aria-hidden="true">${icon('arrowLeft')}</span>
            </a>
            <a href="#/services" class="action-tile home-shortcut-services">
                ${icon('fileText', 'class="ico ico-xl action-icon is-yellow"')}
                <span class="home-shortcut-copy">
                    <span class="home-shortcut-title">اشتراک‌های من</span>
                    <span class="home-shortcut-description">مدیریت و تمدید اشتراک‌ها</span>
                </span>
                <span class="home-shortcut-go" aria-hidden="true">${icon('chevronLeft')}</span>
            </a>
            <a href="${support ? '#/tickets' : '#/orders'}" class="action-tile home-shortcut-support">
                ${icon('shield', 'class="ico ico-xl action-icon is-orange"')}
                <span class="home-shortcut-copy">
                    <span class="home-shortcut-title">${support ? 'پشتیبانی' : 'سفارش‌های من'}</span>
                    <span class="home-shortcut-description">${support ? 'پیگیری درخواست‌ها' : 'پیگیری پرداخت و تحویل'}</span>
                </span>
            </a>
            <a href="#/account" class="action-tile home-shortcut-account">
                ${icon('user', 'class="ico ico-xl action-icon is-blue"')}
                <span class="home-shortcut-copy">
                    <span class="home-shortcut-title">حساب کاربری</span>
                    <span class="home-shortcut-description">اطلاعات حساب</span>
                </span>
            </a>
        </div>`;
}

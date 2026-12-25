/** ستاره‌ها و سیاره‌های پشتِ صفحه‌ی اول (فقط رایانه) — فقط CSS؛ هیچ کتابخانه‌ای دانلود نمی‌شود. */
export default function CosmicScene() {
    return (
        <div className="cosmic-canvas" aria-hidden="true">
            <i className="cs-stars a" /><i className="cs-stars b" />
            <i className="cs-orb moon" /><i className="cs-orb blue" /><i className="cs-orb ring" />
        </div>
    );
}

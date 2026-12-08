import { Link } from '@inertiajs/react';
import '@/../css/space.css';

/** بخشِ صفحه‌ی اول: «کلاسِ آنلاینِ مستقل، بدونِ عضویت در مدرسه». */
export default function OnlineClassPromo({ className = '' }) {
    return (
        <section className={className} id="online-class">
            <div className="sp-promo sm-reveal">
                <div className="sp-promo-in">
                    <div>
                        <span className="sp-kick">🎥 کلاسِ آنلاینِ مستقل</span>
                        <h2>کلاسِ آنلاینِ خودت را داشته باش، بدونِ عضویت در مدرسه</h2>
                        <p>معلمِ خصوصی، آموزشگاه یا دوره‌ی کوتاه؟ درخواست بده؛ پس از تأیید یک لینکِ ثابت می‌گیری. تو با نام کاربری و رمز وارد می‌شوی و شاگردانت فقط با نوشتنِ نام و نام خانوادگی.</p>
                        <div className="sp-cta">
                            <Link href="/online-class" className="btn btn-lg">درخواستِ کلاسِ آنلاین</Link>
                            <Link href="/online-class#how" className="btn btn-lg btn-ghost">چطور کار می‌کند؟</Link>
                        </div>
                    </div>
                    <ul className="sp-feats">
                        <li><i>🖍️</i><span><b>تخته‌ی هوشمند و کتاب و فایل</b>نوشتن، اسلاید، PDF و اشتراکِ صفحه</span></li>
                        <li><i>🎤</i><span><b>صدا و تصویرِ زنده</b>دست بالا، اجازه‌ی صحبت و دوربین برای هر نفر</span></li>
                        <li><i>📊</i><span><b>سؤالِ سریع و گزارشِ فعالیت</b>ببین کدام شاگرد چقدر فعال بوده</span></li>
                    </ul>
                </div>
            </div>
        </section>
    );
}

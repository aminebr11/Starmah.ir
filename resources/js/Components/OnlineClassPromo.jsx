import { Link } from '@inertiajs/react';
import '@/../css/space.css';

/**
 * بخشِ صفحه‌ی اول: «کلاسِ آنلاینِ مستقل، بدونِ عضویت در مدرسه» — هم‌سبکِ پوسته‌ی «خمیرماه»
 * (کارتِ روشن و برجسته، تراشه‌های شناور، دکمه‌های گِرد) با یک «پنجره‌ی کلاس» نمادین.
 */
export default function OnlineClassPromo({ className = '' }) {
    return (
        <section className={className} id="online-class">
            <div className="ocp sm-reveal">
                <div className="ocp-text">
                    <span className="ocp-kick"><i />جدید · کلاسِ آنلاینِ مستقل</span>
                    <h2>کلاسِ آنلاینِ <span className="ocp-hl">خودت</span> را داشته باش</h2>
                    <p>معلمِ خصوصی، آموزشگاه یا دوره‌ی کوتاه؟ بدونِ عضویت در مدرسه درخواست بده؛ پس از تأیید یک لینکِ ثابت می‌گیری. تو با نام کاربری و رمز وارد می‌شوی و شاگردانت فقط با نوشتنِ نام و نام خانوادگی.</p>
                    <ol className="ocp-steps">
                        <li><b>۱</b><span>درخواست<small>ظرفیت و مدت</small></span></li>
                        <li><b>۲</b><span>تأیید و لینک<small>با پیامک</small></span></li>
                        <li><b>۳</b><span>برگزاری<small>همین امروز</small></span></li>
                    </ol>
                    <div className="ocp-cta">
                        <Link href="/online-class" className="btn btn-lg">🎥 درخواستِ کلاسِ آنلاین</Link>
                        <Link href="/online-class#how" className="btn btn-lg btn-ghost">چطور کار می‌کند؟</Link>
                    </div>
                    <div className="ocp-trust"><span>✓ بدونِ نصبِ برنامه</span><span>✓ گوشی و لپ‌تاپ</span><span>✓ یک روز تا سه ماه</span></div>
                </div>

                <div className="ocp-art" aria-hidden="true">
                    <div className="ocp-win">
                        <div className="ocp-bar"><i /><i /><i /><span className="ocp-live">● زنده</span><b>ریاضیِ ششم</b></div>
                        <div className="ocp-body">
                            <div className="ocp-board">
                                <span className="ocp-eq">۲ + ۳ = ۵</span>
                                <span className="ocp-star">⭐</span>
                                <svg viewBox="0 0 120 40" className="ocp-ink"><path d="M4 30 C 30 6, 50 36, 72 14 S 108 24, 116 8" /></svg>
                                <span className="ocp-cam">👩‍🏫</span>
                            </div>
                            <div className="ocp-chat">
                                <p className="me">سلام استاد 👋</p>
                                <p>جوابش ۵ می‌شه!</p>
                                <p className="me">آفرین 🌟</p>
                            </div>
                        </div>
                        <div className="ocp-tools"><span>🎤</span><span>📷</span><span>✋</span><span>😀</span><span>📊</span></div>
                    </div>
                    <span className="ocp-chip c1">✋ دستِ بالا</span>
                    <span className="ocp-chip c2">🖍️ تخته‌ی هوشمند</span>
                    <span className="ocp-chip c3">📊 سؤالِ سریع</span>
                    <span className="ocp-chip c4">👥 کلاسِ گروهی</span>
                </div>
            </div>
        </section>
    );
}

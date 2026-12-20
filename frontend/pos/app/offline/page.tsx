const messages = [
  {
    language: "my",
    heading: "အရောင်းကောင်တာ ချိတ်ဆက်မှုမရှိပါ",
    body: "အရောင်းကောင်တာဖွင့်ဖို့ ပြန်ချိတ်ပါ။ ဝင်ထားတဲ့ အခြား tab ရှိရင် အော့ဖ်လိုင်း ငွေသားအရောင်းကို အဲဒီမှာ သိမ်းနိုင်ပါတယ်။",
    action: "ထပ်စမ်းရန်",
  },
  {
    language: "th",
    heading: "จุดขายออฟไลน์",
    body: "เชื่อมต่ออีกครั้งเพื่อเปิดจุดขาย หากยังมีแท็บจุดขายที่เข้าสู่ระบบอยู่ ให้บันทึกการขายเงินสดออฟไลน์ในแท็บนั้น",
    action: "ลองอีกครั้ง",
  },
  {
    language: "en",
    heading: "Register is offline",
    body: "Reconnect to open the register. If a signed-in register is still open in another tab, you can record offline cash sales there.",
    action: "Try again",
  },
];

export default function OfflinePage() {
  return (
    <main className="offline-home">
      <h1>Ace POS</h1>
      {messages.map(({ language, heading, body, action }) => (
        <section key={language} lang={language}>
          <h2>{heading}</h2>
          <p>{body}</p>
          {/* Retry the document request even if the offline shell has no JavaScript. */}
          <form method="get" action="/">
            <button type="submit">{action}</button>
          </form>
        </section>
      ))}
    </main>
  );
}

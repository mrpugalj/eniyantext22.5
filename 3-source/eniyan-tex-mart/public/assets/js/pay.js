/* Opens Razorpay Checkout for the order on this page, then posts the signed result to our server for verification.
   Loaded only on the payment page (Razorpay's script is never loaded elsewhere). */
(function () {
  "use strict";
  var f = document.getElementById("payForm"), btn = document.getElementById("payBtn");
  if (!f || !btn) return;
  function open() {
    if (typeof window.Razorpay !== "function") { alert("The payment window could not load. Check your connection and try again."); return; }
    var rz = new window.Razorpay({
      key: f.dataset.key, order_id: f.dataset.order, amount: +f.dataset.amount, currency: "INR",
      name: "Eniyan Tex Mart", description: "Order #" + f.dataset.number,
      prefill: { name: f.dataset.name, email: f.dataset.email, contact: f.dataset.phone },
      theme: { color: "#4b1d31" },
      handler: function (r) {
        f.elements.razorpay_order_id.value = r.razorpay_order_id;
        f.elements.razorpay_payment_id.value = r.razorpay_payment_id;
        f.elements.razorpay_signature.value = r.razorpay_signature;
        btn.disabled = true; btn.textContent = "Confirming payment…";
        f.submit();
      },
      modal: { ondismiss: function () { btn.disabled = false; } }
    });
    rz.on("payment.failed", function () { btn.disabled = false; });
    btn.disabled = true; rz.open();
  }
  btn.addEventListener("click", open);
})();

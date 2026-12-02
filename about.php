<?php
require __DIR__ . '/includes/config.php';
$pageTitle = 'About Haleef'; $currentPage = 'about';
require __DIR__ . '/includes/header.php';
?>
<section class="about-opening">
    <div class="container about-opening-grid">
        <div class="about-mark"><img src="/assets/images/haleef-logo.webp" alt="" aria-hidden="true"><span>Ally · Companion · Partner</span></div>
        <div class="about-opening-copy"><span class="eyebrow">About Haleef</span><h1>The strongest events are built <em>together.</em></h1><p>Haleef means ally or companion in Arabic. The name expresses how we work: close to the objective, committed to the team and accountable for the outcome.</p></div>
    </div>
</section>
<section class="section story"><div class="container inner-grid"><div><span class="eyebrow">Why Haleef</span><h2>Purpose before production.</h2></div><div><p class="lead">We believe successful business events are not measured by how busy the room looks. They are measured by the quality of the conversation, the relevance of the people and what becomes possible afterwards.</p><p>Based in the UAE and working across the Middle East and Africa, Haleef partners with companies, institutions, associations and event owners to create experiences that inform, connect and move industries forward.</p></div></div></section>
<?php if (false): // Temporarily hide the About-page founder panel. ?>
<section class="founder founder-page section" id="founder"><div class="container founder-grid"><div class="founder-image-wrap"><img src="/assets/images/fahd-ali-akmal.jpg" alt="Fahd Ali Akmal" width="640" height="960"><span class="founder-stamp"><b>20</b> years<br>in events</span></div><div class="founder-copy"><span class="eyebrow">Founder & Managing Partner</span><h2>Fahd Ali Akmal</h2><p class="lead">Fahd is a conference producer and events strategist with 20 years of experience building influential B2B conferences, summits, awards programmes and exhibition-led events across the Middle East, Africa and Asia.</p><p>His events career began in Dubai in 2005. Starting in delegate sales gave him an early understanding of what persuades professionals to enter a room, invest their time and join an industry conversation. He later moved into conference production, shaping the content, speakers, commercial relationships and experiences behind successful business events.</p><p>His work spans banking, fintech, payments, healthcare and education. Fahd founded Haleef on a simple belief: every programme should serve a clear purpose, every participant should have a reason to be in the room and every detail should contribute to a meaningful outcome.</p><a class="text-link" href="https://ae.linkedin.com/in/fahdaliakmal" target="_blank" rel="noopener">Connect with Fahd on LinkedIn ↗</a></div></div></section>
<?php endif; ?>
<?php require __DIR__ . '/includes/cta.php'; require __DIR__ . '/includes/footer.php'; ?>

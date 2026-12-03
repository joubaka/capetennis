from pathlib import Path
from reportlab.pdfgen import canvas
from reportlab.platypus import SimpleDocTemplate, Paragraph, Spacer, Table, TableStyle, PageBreak, KeepTogether
from reportlab.lib import colors
from reportlab.lib.styles import ParagraphStyle
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.lib.enums import TA_LEFT
from pypdf import PdfReader

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / 'output/pdf/Cape_Tennis_Programme_Overview.pdf'
OUT.parent.mkdir(parents=True, exist_ok=True)
for name, filename in [('Body','calibri.ttf'),('Bold','calibrib.ttf'),('Light','calibril.ttf')]:
    pdfmetrics.registerFont(TTFont(name, 'C:/Windows/Fonts/'+filename))
pdfmetrics.registerFontFamily('Body',normal='Body',bold='Bold',italic='Body',boldItalic='Bold')
NAVY=colors.HexColor('#153448'); TEAL=colors.HexColor('#087F83'); INK=colors.HexColor('#263D49'); MUTED=colors.HexColor('#5A6D76'); PALE=colors.HexColor('#EFF6F6')
styles={
 'kicker':ParagraphStyle('kicker',fontName='Bold',fontSize=9,leading=12,textColor=TEAL,spaceAfter=10),
 'title':ParagraphStyle('title',fontName='Light',fontSize=30,leading=33,textColor=NAVY,spaceAfter=14),
 'intro':ParagraphStyle('intro',fontName='Body',fontSize=12.5,leading=17,textColor=INK,spaceAfter=13),
 'body':ParagraphStyle('body',fontName='Body',fontSize=11.3,leading=15.4,textColor=INK,spaceAfter=9),
 'h':ParagraphStyle('h',fontName='Bold',fontSize=13,leading=17,textColor=TEAL,spaceBefore=9,spaceAfter=5,keepWithNext=True),
 'small':ParagraphStyle('small',fontName='Body',fontSize=8.5,leading=11.2,textColor=MUTED,spaceAfter=7),
 'stat':ParagraphStyle('stat',fontName='Bold',fontSize=23,leading=26,textColor=NAVY),
 'label':ParagraphStyle('label',fontName='Body',fontSize=10,leading=13,textColor=INK),
}
story=[]
def p(text,style='body'): story.append(Paragraph(text,styles[style]))
def h(text): p(text,'h')
def start(n,title,lead):
    if n>1: story.append(PageBreak())
    p(f'PROGRAMME OVERVIEW  /  0{n}','kicker'); p(title,'title'); p(lead,'intro')

start(1,'Cape Tennis','Connecting participation, competition and player development.')
p('Cape Tennis brings event administration and player development support into one connected platform. It helps players find suitable competition, gives families clearer information, supports coaches with competitive context and equips organisers to deliver well-managed events.')
h('Our reach at a glance')
rows=[]
for a,b in [(('3,944','Registered user accounts'),('4,007','Player profiles')),(('41','Published events on the 2026 calendar'),('4,062','Recorded scored matches in 2026 events to date'))]:
    rows.append([ [Paragraph(a[0],styles['stat']),Paragraph(a[1],styles['label'])], [Paragraph(b[0],styles['stat']),Paragraph(b[1],styles['label'])] ])
t=Table(rows,colWidths=[241,241],hAlign='LEFT')
t.setStyle(TableStyle([('BACKGROUND',(0,0),(-1,-1),PALE),('VALIGN',(0,0),(-1,-1),'TOP'),('LEFTPADDING',(0,0),(-1,-1),14),('RIGHTPADDING',(0,0),(-1,-1),14),('TOPPADDING',(0,0),(-1,-1),12),('BOTTOMPADDING',(0,0),(-1,-1),13),('LINEBELOW',(0,0),(-1,0),3,colors.white),('LINEAFTER',(0,0),(0,-1),3,colors.white)]))
story.append(t);story.append(Spacer(1,10))
p('Live-system snapshot: 3 December 2026. Accounts and player profiles are separate measures, not a combined participation total. The calendar includes two future events. Matches count recorded played scores, excluding unplayed fixtures and automatic advances; results held only in attachments are outside this count.','small')
h('A track record across six seasons')
p('Published event records date back to February 2021, spanning six calendar seasons through 2026. The live system preserves a substantial history of repeat participation and team administration:')
history=[]
for value,label in [('17,216','Historical event/division entries'),('745','Team rosters with players'),('247','Published events dated to the snapshot')]:
    history.append([Paragraph(value,styles['stat']),Paragraph(label,styles['label'])])
ht=Table([history],colWidths=[161,160,161],hAlign='LEFT')
ht.setStyle(TableStyle([('BACKGROUND',(0,0),(-1,-1),PALE),('VALIGN',(0,0),(-1,-1),'TOP'),('LEFTPADDING',(0,0),(-1,-1),12),('RIGHTPADDING',(0,0),(-1,-1),10),('TOPPADDING',(0,0),(-1,-1),12),('BOTTOMPADDING',(0,0),(-1,-1),12),('LINEAFTER',(0,0),(1,0),3,colors.white)]))
story.append(ht);story.append(Spacer(1,9))
p('Entries count distinct registration/division pairs for events dated from 2021 to the snapshot, including archived and withdrawn history; pending checkouts and administrative-error cancellations are excluded. They are not unique players or a paid-entry total. Rosters are team records with assigned players, not unique clubs or schools. Published event records establish calendar history, not independently verified completion.','small')
p('This record demonstrates sustained operational use across multiple seasons. Registration, payments, draws, scheduling, communication and player histories are connected within one programme, supporting continuity between events.')

start(2,'Delivering well-organised competition','Practical tools for the full event journey, from registration to published results.')
h('Registration that reflects real circumstances')
p('Registration brings together player information, event requirements, entry status and payment administration. A parent, guardian or another sponsor may pay for participation, while financial responsibility remains separate from access to a player\'s private information.')
p('Event-specific eligibility, invitations and agreements remain part of the process, helping organisers apply requirements consistently and making participation practical for families.')
h('Formats suited to the purpose')
p('Cape Tennis supports round-robin groups, knockout draws, playoffs and formats that provide additional matches or establish further finishing positions. Organisers can choose a structure suited to their field, facilities, available time and development objectives.')
p('Where the format allows, players can continue competing after an initial loss. Clear names, scores, progression and published schedule details help families follow the event and understand what comes next.')
h('Scheduling around the playing experience')
p('A useful schedule considers court availability, player rest, group rounds, existing assignments and the results required before later matches can begin. Planning and review tools help organisers balance these requirements before publishing the programme.')
p('When changes are necessary, the relationship between the draw, the affected matches and the wider schedule remains important. This supports clearer communication and more consistent event management.')
h('Managing changes and team participation')
p('Withdrawals and corrected scores can affect rosters, progression and standings. Cape Tennis supports these changes while retaining relevant history, helping organisers maintain a coherent competition record.')
p('Team and representative events add nominations, invitations, responses, roster places and regional coordination. The programme distinguishes between nomination, acceptance, registration and active participation, giving organisers a structured way to follow up outstanding decisions.')

start(3,'Making results useful for development','A continuing competitive record that supports informed conversations.')
h('Continuity between events')
p('A player\'s history provides context for their competitive experience: the events entered, opposition faced and results available for review. Keeping those records connected reduces the fragmentation that occurs when information is spread across spreadsheets, messages and tournament documents.')
p('Each event can contribute to a longer record, helping players, families and coaches look beyond a single result when discussing development.')
h('Cape Tennis Rating (CTR)')
p('CTR provides an additional reference point for understanding competitive performance. It places available results in context and supports discussion about suitable competition, alongside observation, experience and coaching judgement.')
p('Red, Orange and Green/Yellow rating pools remain separate. A rating from one ball level is not presented as an equivalent rating in another. The programme also recognises that a limited competitive record carries less certainty than a more strongly supported assessment.')
h('Understanding the next step')
p('Pathway guidance helps families explore competition options that relate to the player\'s competitive context. It offers a starting point for discussion with a coach without replacing coaching advice or establishing official qualification or selection.')
p('Different players may need confidence, more regular participation, stronger opposition or experience in another format. Guidance should leave room for these differences rather than assume one fixed route suits everyone.')
h('Supporting the player, parent and coach')
p('Enhanced player views bring relevant histories and insights together for authorised users. The purpose is to make information understandable: where a result fits, what evidence supports an assessment and which questions may be useful to discuss.')
p('Coaches remain central to assessing technique, movement, tactics, confidence and readiness. Cape Tennis adds organised competitive context that can make those conversations more specific and connect training with future participation.')

start(4,'The care behind the programme','Attention to everyday details, with more local opportunities through coaches.')
h('Communication with a clear purpose')
p('Invitations, reminders, announcements, registration updates and result notifications serve different purposes. Cape Tennis supports those distinctions so communication can reflect the event and the recipient\'s involvement.')
p('A player may have more than one appropriate family contact. Keeping people informed is balanced with controlling who can make decisions or access private information.')
h('Clear financial and information boundaries')
p('Payments, credits, withdrawals and refunds are connected to participation but require their own clear records. Attention to who paid, what the payment covered and what changed gives organisers a structured basis for answering questions and following up exceptions.')
p('Different users also need different information. Public draws and results, private player information, registration administration and financial tools have distinct access requirements.')
h('Support when circumstances change')
p('A withdrawal after draw preparation, a newly available team place, a corrected score or a revised schedule can create considerable follow-up work. Cape Tennis treats these situations as part of delivering the programme, supporting consistent responses and retaining relevant history.')
h('Expanding participation through coaches')
p('Cape Tennis is in the process of connecting coaches more closely with the programme, enabling them to host their own events and link suitable competition results into CTR.')
p('The aim is more local opportunities for players to enter organised competition, build a competitive record and find appropriate playing opportunities within their region. Coaches can introduce players through the communities they already serve, creating an accessible bridge from lessons and informal play into competition.')
p('As this connection develops, the intention is to grow participation and the availability of meaningful competition closer to home. It gives coaches a practical way to connect their development work with a wider competitive programme.')
story.append(Spacer(1,7))
p('<b>Our focus:</b> helping more people participate in well-organised tennis, supporting their development and equipping the people behind the programme to deliver it consistently.','intro')

def decorate(c,doc):
    w,h=doc.pagesize
    c.setFillColor(NAVY);c.rect(0,h-12,w,12,fill=1,stroke=0)
    c.setFont('Bold',9);c.setFillColor(NAVY);c.drawString(56,h-39,'CAPE TENNIS')
    c.setFont('Body',8.5);c.setFillColor(MUTED);c.drawRightString(w-56,h-39,'Programme & Platform')
    c.setStrokeColor(colors.HexColor('#D8E4E7'));c.line(56,46,w-56,46)
    c.setFont('Body',8);c.drawString(56,31,'Programme overview  |  3 December 2026')
    c.drawRightString(w-56,31,f'{doc.page} / 4')

doc=SimpleDocTemplate(str(OUT),pagesize=(595.2756,841.8898),rightMargin=56,leftMargin=56,topMargin=66,bottomMargin=62,title='Cape Tennis | Programme and Platform Overview',author='Cape Tennis')
doc.build(story,onFirstPage=decorate,onLaterPages=decorate)
r=PdfReader(str(OUT))
assert len(r.pages)==4, f'Expected 4 pages, got {len(r.pages)}'
text='\n'.join(page.extract_text() for page in r.pages)
for value in ['3,944','4,007','4,062','41','17,216','745','247','February 2021']: assert value in text
for value in ['1,210','2,852','TSA','collaboration']: assert value not in text
print(str(OUT))
print('Verified 4 pages; figures and requested exclusions checked.')

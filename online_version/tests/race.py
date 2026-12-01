import sys, concurrent.futures as cf
sys.argv=['x']; exec(open(__file__.replace('race.py','e2e.py')).read().split("teacher = opener()")[0])
teacher=opener(); c,k,h,_=new_game(teacher, police=True, rounds=3)
kids=[]
for i in range(6):          # MAX_PLAYERS
    op=opener(); st,r=api(op,'join',{'c':c,'h':h,'name':f'Kid{i}'},True); kids.append((op,r['t']))
api(teacher,'start',{'c':c,'k':k},True)
import random
for rnd in (1,2,3):
    cards=[random.choice('FTC') for _ in kids]
    with cf.ThreadPoolExecutor(6) as ex:
        res=list(ex.map(lambda a: api(a[0][0],'play',{'c':c,'h':h,'t':a[0][1],'card':a[1],'round':rnd},True), zip(kids,cards)))
    errs=[r for st,r in res if not r.get('ok')]
    st,s=api(teacher,'hstate',{'c':c,'k':k})
    print('round',rnd,'errors',errs,'-> now round',s['round'],s['phase'],'resolved rounds',len(s['rounds']), 'cards', ''.join(cards))
tot=sum(p['total'] for p in s['players']); print('total points',tot)

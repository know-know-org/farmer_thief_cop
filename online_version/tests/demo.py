import sys, json
exec(open(sys.argv[1]).read().split("teacher = opener()")[0])
names=['Ana','Ben','Chiara','Dario','Elif','Finn']
def setup(rounds, plays, **s):
    t=opener(); c,k,h,_=new_game(t, rounds=rounds, **s); kids={}
    for n in names:
        op=opener(); st,r=api(op,'join',{'c':c,'h':h,'name':n},True); kids[n]=r['t']
    api(t,'start',{'c':c,'k':k},True)
    for rnd,cards in enumerate(plays,1):
        for n,card in zip(names,cards):
            if card!='-': api(opener(),'play',{'c':c,'h':h,'t':kids[n],'card':card,'round':rnd},True)
    return dict(c=c,k=k,h=h,tokens=kids)
out={'lobby':None}
t=opener(); c,k,h,_=new_game(t, police=True, rounds=5, players=6)
for n in names: api(opener(),'join',{'c':c,'h':h,'name':n},True)
out['lobby']=dict(c=c,k=k,h=h)
out['playing']=setup(6,['FFTFCF','FTFFFT','-T-F-C'],police=True)
out['finished']=setup(3,['FFTFCF','FTFFFT','TFFCFF'],police=True)
out['live']=setup(3,['FFFFFF','FFTFFF','FFFFCF'],police=True,goal='live')
print(json.dumps(out))
